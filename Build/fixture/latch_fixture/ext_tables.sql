#
# All business columns for tx_latchfixture_book are declared in the TCA
# (Configuration/TCA/tx_latchfixture_book.php) and synthesised into SQL by
# TYPO3 14's DefaultTcaSchema - see the comment at the top of that file.
# Only an index, which schema synthesis does not derive from TCA, is added
# here so re-imports with --truncate stay cheap to look up by source id.
#
CREATE TABLE tx_latchfixture_book (
    KEY gutenberg_id (gutenberg_id)
);
