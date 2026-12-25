# Sourced once by the PostgreSQL image, only while its data directory is empty.
psql --username "$POSTGRES_USER" --dbname postgres --no-psqlrc --set ON_ERROR_STOP=1 <<'SQL'
\getenv database_password DATABASE_APP_PASSWORD
CREATE ROLE symfony_app LOGIN PASSWORD :'database_password';
CREATE DATABASE symfony OWNER symfony_app;
SQL
unset DATABASE_APP_PASSWORD
