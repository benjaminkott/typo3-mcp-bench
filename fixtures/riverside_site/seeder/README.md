# content_import

Build-time tooling, deliberately kept out of the fixture extension.

It creates the fixture's live state through TYPO3's DataHandler, and it is
installed only while a database fixture is being generated — never in a target
that a measurement runs against.

The reason is not tidiness. This code spells out what the fixture contains: the
content element identifiers, the FlexForm payload, the page tree, the
localisation. Several cases ask an agent exactly those questions. Shipped inside
the extension under test, it would be a file that answers them by grep — lifting
both arms, lifting the control arm most, and shrinking the very gap the
benchmark measures.
