-- Optional performance index for TiDB Cloud Starter instances/regions that
-- support FULLTEXT indexes. It is not required by application queries.
-- Confirm the TiDB Cloud plan and region before running. Not supported on
-- TiDB Cloud Essential, Premium, BYOC, or Dedicated.
-- Select the target database in TiDB Cloud before running this optional index.

ALTER TABLE annonce
    ADD FULLTEXT INDEX ft_annonce_search (title, description);
