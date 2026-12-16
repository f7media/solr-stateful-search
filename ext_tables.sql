#
# Permalinks: one row per shared search state (site, page, language, plugin, canonical state).
#
# permalink_key is the short identifier at the end of a permalink URL (`KEY` itself is reserved in
# SQL). state_hash is UNIQUE: two visitors sharing the same state at the same moment must get one
# key, and the database is what makes that true under concurrency (the minter inserts first and
# re-reads on a duplicate). last_accessed is indexed for the garbage-collection command.
#
# state is TEXT, not JSON, on purpose. MariaDB aliases JSON to LONGTEXT + a CHECK
# constraint, so Doctrine reports a permanent pending schema change and `database:updateschema`
# stops being a usable signal.
#
CREATE TABLE tx_solrstatefulsearch_permalink
(
    uid            INT(11)      NOT NULL AUTO_INCREMENT,
    permalink_key  VARCHAR(16)  DEFAULT '' NOT NULL,
    state_hash     CHAR(64)     DEFAULT '' NOT NULL,
    state          TEXT,
    plugin_id      INT(11)      DEFAULT 0 NOT NULL,
    page_id        INT(11)      DEFAULT 0 NOT NULL,
    site           VARCHAR(255) DEFAULT '' NOT NULL,
    language_id    INT(11)      DEFAULT 0 NOT NULL,
    created_at     INT(11)      DEFAULT 0 NOT NULL,
    last_accessed  INT(11)      DEFAULT 0 NOT NULL,
    access_count   INT(11)      DEFAULT 0 NOT NULL,

    PRIMARY KEY (uid),
    UNIQUE KEY uniq_permalink_key (permalink_key),
    UNIQUE KEY uniq_state_hash (state_hash),
    KEY idx_last_accessed (last_accessed)
);
