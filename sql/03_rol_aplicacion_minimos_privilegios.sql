-- ==============================================================================
-- SIGCM — Rol de aplicación PostgreSQL 17 con mínimos privilegios (#47)
-- ==============================================================================
-- Este rol ejecuta únicamente DML y procedimientos almacenados (sin DDL ni
-- propiedad de tablas). Las migraciones siguen ejecutándose con el rol dueño.
-- La contraseña se asigna fuera del repositorio con:
--   ALTER ROLE sigcm_app PASSWORD :'pwd';

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'rol_sigcm_app') THEN
        CREATE ROLE rol_sigcm_app NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sigcm_app') THEN
        CREATE ROLE sigcm_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;
    END IF;
END
$$;

GRANT rol_sigcm_app TO sigcm_app;

-- Bloquear DDL explícitamente en el esquema public.
REVOKE CREATE ON SCHEMA public FROM rol_sigcm_app;
REVOKE CREATE ON SCHEMA public FROM sigcm_app;
GRANT USAGE ON SCHEMA public TO rol_sigcm_app;

-- Permisos DML sobre tablas, secuencias y rutinas existentes.
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO rol_sigcm_app;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO rol_sigcm_app;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO rol_sigcm_app;
GRANT EXECUTE ON ALL PROCEDURES IN SCHEMA public TO rol_sigcm_app;

-- Permisos por defecto para objetos creados por futuras migraciones del rol dueño.
ALTER DEFAULT PRIVILEGES IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO rol_sigcm_app;
ALTER DEFAULT PRIVILEGES IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO rol_sigcm_app;
ALTER DEFAULT PRIVILEGES IN SCHEMA public
    GRANT EXECUTE ON FUNCTIONS TO rol_sigcm_app;
