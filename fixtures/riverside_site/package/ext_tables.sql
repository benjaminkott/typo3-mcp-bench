CREATE TABLE tt_content (
	tx_riversidesite_teaser varchar(255) DEFAULT '' NOT NULL,
	tx_riversidesite_level int(11) DEFAULT '0' NOT NULL,
	tx_riversidesite_related int(11) DEFAULT '0' NOT NULL
);

CREATE TABLE tx_riversidesite_item (
	title varchar(255) DEFAULT '' NOT NULL,
	subtitle varchar(255) DEFAULT '' NOT NULL,
	weight int(11) DEFAULT '0' NOT NULL,
	is_featured smallint(5) unsigned DEFAULT '0' NOT NULL
);
