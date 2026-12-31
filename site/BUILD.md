# Building this site

- Requirements: PHP 8.2+, MySQL/MariaDB with the HSK corpus loaded locally, `composer`-free (plain PDO).
- Configuration is environment-only (no secrets in the tree):
  `HSK_DB_HOST`, `HSK_DB_PORT`, `HSK_DB_NAME`, `HSK_DB_USER`, `HSK_DB_PASS`,
  `HSK_BUILD_DATE` (freeze for byte-identical rebuilds), `HSK_PRODUCTS_JSON` (optional merch card; unset = section absent),
  `HSK_OUTLINE_TEXT` / `HSK_OUTLINE_PDF` (optional archival outline inputs for the seed/audit tools; not shipped in this repo).
- Build: `php code/build_free_lists.php` writes the static site to `../release` (git-ignored).
- Checks: `php code/qc/hsk_gate.php ../release` (structural + link + manifest assertions).
- Hosting is a static site; no server-side code runs in production.
