-- The part of infra/compose/tools/provision.py that the migrations depend on, for one throwaway database.
-- Run as superuser, connected to that database. The three roles are shared by all test databases.
DO $$
BEGIN
    EXECUTE format('ALTER DATABASE %I OWNER TO catalog_migrate', current_database());
    EXECUTE format('REVOKE ALL ON DATABASE %I FROM PUBLIC', current_database());
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO catalog_app, catalog_relay', current_database());
END
$$;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO catalog_app, catalog_relay;
ALTER DEFAULT PRIVILEGES FOR ROLE catalog_migrate IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO catalog_app;
ALTER DEFAULT PRIVILEGES FOR ROLE catalog_migrate IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO catalog_app;
ALTER DEFAULT PRIVILEGES FOR ROLE catalog_migrate REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
