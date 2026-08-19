import type { ArmSummary, RunManifest } from '../types'

/**
 * What produced these numbers.
 *
 * Every other view answers "how well did it do". This one answers "compared to
 * what, measured with which instrument, against which version" — the questions
 * a reader has to be able to settle before a percentage means anything, and the
 * ones that go unasked when results arrive as a table.
 *
 * It matters most for results that arrive from someone else's machine. A
 * subject moves weekly, a judge can be swapped in one uncommitted line, and an
 * arm id carries neither.
 *
 * Everything here describes the run that was *planned*, because the manifest is
 * written before the first case is asked. A sweep still in flight therefore
 * names tools that have not produced a row yet, so each one says how many it
 * has — otherwise the panel reads as a claim about results that do not exist.
 */
export function Provenance({ manifest, arms }: { manifest: RunManifest; arms: ArmSummary[] }) {
    const fingerprint = manifest.fingerprint
    const subjects = Object.entries(manifest.subjects ?? {})
    const models = Object.entries(manifest.models ?? {})
    const targets = Object.entries(manifest.targets ?? {})
    const harnesses = Object.entries(manifest.harness_versions ?? {})
    const judge = manifest.judge
    const hosts = manifest.hosts ?? []

    return (
        <div className="provenance">
            {fingerprint && (
                <section className="prov-block prov-fingerprint">
                    <div className="fp-head">
                        <h3>Fingerprint</h3>
                        <p className="prov-digest mono">{fingerprint.digest}</p>
                    </div>
                    <dl className="fp-parts">
                        {Object.entries(fingerprint.parts).map(([part, digest]) => (
                            <div key={part}>
                                <dt>{part}</dt>
                                <dd className="mono">{digest}</dd>
                                {/* A digest is the authority and not the answer: it
                                    settles whether two tables may be joined and says
                                    nothing about what was joined. */}
                                {glossFor(part, manifest) && (
                                    <dd className="fp-gloss">{glossFor(part, manifest)}</dd>
                                )}
                            </div>
                        ))}
                    </dl>
                    <p className="note">
                        Rows from another submission join these only if all three parts match. Models,
                        harnesses and subjects are absent on purpose — those are the axes contributors are
                        meant to differ on.
                    </p>
                </section>
            )}

            <div className="prov-cards">
                {subjects.length > 0 && (
                    <section className="prov-block">
                        <h3>Tools under test</h3>
                        <dl className="prov-list">
                            {subjects.map(([name, subject]) => (
                                <div key={name}>
                                    <dt>
                                        {name}
                                        <span className="prov-rows">{rowsFor(name, arms)}</span>
                                    </dt>
                                    <dd>
                                        <span className="mono">{shortVersion(subject.version)}</span>
                                        <span className="muted">
                                            {' '}
                                            {subject.package ?? subject.source}
                                            {subject.constraint ? ` · ${subject.constraint}` : ''}
                                        </span>
                                        {/* Where the code came from and which command
                                            switched it on is the whole definition of a
                                            treatment arm. */}
                                        {(subject.install ?? []).length > 0 && (
                                            <span className="prov-cmd mono">{subject.install.join(' ')}</span>
                                        )}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        <p className="note">
                            The arm id carries the subject's name and not its revision. Two runs naming one
                            tool at two revisions measured two pieces of software.
                        </p>
                    </section>
                )}

                {models.length > 0 && (
                    <section className="prov-block">
                        <h3>Models</h3>
                        <dl className="prov-list">
                            {models.map(([name, model]) => (
                                <div key={name}>
                                    <dt>
                                        {name}
                                        {budget(model.variant, model.effort) && (
                                            <span className="prov-rows">{budget(model.variant, model.effort)}</span>
                                        )}
                                    </dt>
                                    <dd className="mono">{model.id}</dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                )}

                <section className="prov-block">
                    <h3>Judge</h3>
                    {judge && judge.enabled !== false ? (
                        <dl className="prov-list">
                            <div>
                                <dt>
                                    {judge.model ?? 'unnamed'}
                                    <span className="prov-rows">
                                        {[judge.harness, budget(judge.variant, judge.effort)]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                </dt>
                                <dd className="mono">{judge.model_id ?? '—'}</dd>
                            </div>
                        </dl>
                    ) : (
                        <p className="empty">
                            {judge ? 'Judging was disabled for this run.' : 'This run predates the judge being recorded.'}
                        </p>
                    )}
                </section>

                {harnesses.length > 0 && (
                    <section className="prov-block">
                        <h3>Harnesses</h3>
                        <dl className="prov-list prov-pairs">
                            {harnesses.map(([name, version]) => (
                                <div key={name}>
                                    <dt>{name}</dt>
                                    <dd className="muted">{version}</dd>
                                </div>
                            ))}
                        </dl>
                        {manifest.harness_policy && (
                            <details className="prov-policy">
                                {/* Shown raw rather than interpreted. Each harness spells its
                                    own configuration differently, and a UI that translated
                                    them would be one more hand-maintained description of
                                    something that changes with the next release. */}
                                <summary>What the agent could reach</summary>
                                <pre>{JSON.stringify(manifest.harness_policy, null, 2)}</pre>
                            </details>
                        )}
                    </section>
                )}

                {targets.length > 0 && (
                    <section className="prov-block">
                        <h3>Target</h3>
                        <dl className="prov-list">
                            {targets.map(([name, target]) => (
                                <div key={name}>
                                    <dt>
                                        {name}
                                        <span className="prov-rows">{target.driver}</span>
                                    </dt>
                                    <dd>
                                        {shortTypo3(target.typo3_version) ?? target.driver}
                                        <span className="muted">
                                            {target.php_version ? ` · PHP ${target.php_version}` : ''}
                                            {target.revision ? ` · ${shortVersion(target.revision)}` : ''}
                                        </span>
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                )}

                {manifest.host && (
                    <section className="prov-block">
                        <h3>Recorded on</h3>
                        <dl className="prov-list">
                            <div>
                                {/* Every machine behind the table. One host named as though
                                    it were the only one hides that there was only one — and
                                    the OS and PHP below belong to a single submission, so
                                    they are only stated when there is only one. */}
                                <dt>{hosts.length > 1 ? hosts.join(', ') : manifest.host.hostname}</dt>
                                <dd className="muted">
                                    {hosts.length > 1
                                        ? `${hosts.length} machines`
                                        : [manifest.host.os, manifest.host.php && `PHP ${manifest.host.php}`]
                                              .filter(Boolean)
                                              .join(' · ')}
                                </dd>
                            </div>
                        </dl>
                    </section>
                )}
            </div>
        </div>
    )
}

/**
 * What a fingerprint part is a digest *of*.
 *
 * Read off the manifest rather than described by hand, so a run recorded before
 * a part was written down says nothing instead of saying something stale.
 */
function glossFor(part: string, manifest: RunManifest): string {
    if (part === 'cases') {
        const count = manifest.cases?.length ?? 0
        return count === 0 ? '' : `${count} case${count === 1 ? '' : 's'}`
    }
    if (part === 'fixtures') {
        return Object.keys(manifest.fixtures ?? {}).join(', ')
    }
    if (part === 'targets') {
        return Object.keys(manifest.targets ?? {}).join(', ')
    }

    return ''
}

/**
 * A derived provision carries its subject's name, so the arms that ran a tool
 * are the arms named after it. Zero of them is the normal state of a sweep that
 * has not reached its treatment arms yet, and it is worth saying out loud.
 */
function rowsFor(subject: string, arms: ArmSummary[]): string {
    const rows = arms.filter((arm) => arm.provision === subject).reduce((total, arm) => total + arm.runs, 0)

    return rows === 0 ? 'no rows yet' : `${rows} row${rows === 1 ? '' : 's'}`
}

/**
 * `vendor/bin/typo3 --version` answers with the application context and the PHP
 * version as well, both of which are already stated beside it. What is left is
 * the one fact the row is for.
 */
function shortTypo3(version: string | undefined): string | undefined {
    return version?.split(' (')[0]
}

/** A commit is unreadable at full length and unambiguous at eight characters; a release tag is neither. */
function shortVersion(version: string | null | undefined): string {
    if (!version) {
        return '—'
    }
    return /^[0-9a-f]{40}$/.test(version) ? version.slice(0, 8) : version
}

function budget(variant: string | null | undefined, effort: string | null | undefined): string {
    return variant ?? effort ?? ''
}
