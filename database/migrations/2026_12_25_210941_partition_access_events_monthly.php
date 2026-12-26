<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $this->start(true);

            DB::unprepared(<<<'SQL'
                -- La clave de partición forma parte de cada PK local. El registro
                -- auxiliar mantiene el contrato global de los IDs usados en sesión.
                CREATE TABLE access_event_ids (id bigint PRIMARY KEY);
                CREATE TRIGGER immutable_access_event_ids BEFORE UPDATE OR DELETE OR TRUNCATE
                    ON access_event_ids FOR EACH STATEMENT EXECUTE FUNCTION deny_access_event_changes();

                CREATE FUNCTION public.reserve_access_event_id() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    INSERT INTO public.access_event_ids(id) VALUES (NEW.id);
                    RETURN NULL;
                END $$;
                CREATE TRIGGER reserve_access_event_id AFTER INSERT ON access_events
                    FOR EACH ROW EXECUTE FUNCTION public.reserve_access_event_id();

                CREATE TABLE access_events_default PARTITION OF access_events DEFAULT;
                CREATE TRIGGER immutable_access_events BEFORE UPDATE OR DELETE OR TRUNCATE
                    ON access_events_default FOR EACH STATEMENT EXECUTE FUNCTION deny_access_event_changes();

                -- Solo el propietario puede ejecutar DDL. Los procesos web no
                -- necesitan crear tablas, ni siquiera durante el cambio de mes.
                CREATE FUNCTION public.prepare_access_event_month(month_start date) RETURNS void
                    LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
                DECLARE
                    child text := 'access_events_' || to_char(month_start, 'YYYY_MM');
                    lower_bound timestamptz := month_start::timestamp AT TIME ZONE 'America/La_Paz';
                    upper_bound timestamptz := (month_start + interval '1 month') AT TIME ZONE 'America/La_Paz';
                BEGIN
                    IF month_start IS NULL OR extract(day FROM month_start) <> 1 THEN
                        RAISE EXCEPTION 'Se requiere el primer día del mes';
                    END IF;
                    IF EXISTS (SELECT 1 FROM pg_inherits
                               WHERE inhparent = 'public.access_events'::regclass
                               AND inhrelid = to_regclass('public.' || child)) THEN
                        RETURN;
                    END IF;
                    -- Si la preparación se retrasó, no mover ni borrar accesos históricos.
                    IF EXISTS (SELECT 1 FROM public.access_events_default
                               WHERE occurred_at >= lower_bound AND occurred_at < upper_bound) THEN
                        RETURN;
                    END IF;
                    EXECUTE format('CREATE TABLE public.%I PARTITION OF public.access_events FOR VALUES FROM (%L) TO (%L)',
                                   child, lower_bound, upper_bound);
                    -- Los triggers de sentencia del padre no se heredan en las hijas.
                    EXECUTE format('CREATE TRIGGER immutable_access_events BEFORE UPDATE OR DELETE OR TRUNCATE
                        ON public.%I FOR EACH STATEMENT EXECUTE FUNCTION public.deny_access_event_changes()', child);
                END $$;

                SELECT public.prepare_access_event_month(month_start) FROM (
                    SELECT DISTINCT date_trunc('month', occurred_at AT TIME ZONE 'America/La_Paz')::date AS month_start
                    FROM access_events_previous
                    UNION
                    SELECT (date_trunc('month', now() AT TIME ZONE 'America/La_Paz') + n * interval '1 month')::date
                    FROM generate_series(-1, 12) n
                ) AS months;
                SQL);

            $this->finish();
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $this->start(false);
            $this->finish();

            DB::unprepared(<<<'SQL'
                DROP FUNCTION public.prepare_access_event_month(date);
                DROP FUNCTION public.reserve_access_event_id();
                DROP TABLE access_event_ids;
                SQL);
        });
    }

    private function start(bool $partitioned): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '5s';
            LOCK TABLE access_events IN ACCESS EXCLUSIVE MODE;
            ALTER TABLE access_events RENAME TO access_events_previous;
            SQL);

        $key = $partitioned ? 'id, occurred_at' : 'id';
        $partition = $partitioned ? 'PARTITION BY RANGE (occurred_at)' : '';

        DB::unprepared(<<<SQL
            CREATE TABLE access_events (
                LIKE access_events_previous INCLUDING DEFAULTS INCLUDING CONSTRAINTS,
                CONSTRAINT access_events_rebuild_key PRIMARY KEY ($key),
                CONSTRAINT access_events_actor_user_id_foreign FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT access_events_site_id_foreign FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE RESTRICT,
                CONSTRAINT access_events_patient_id_foreign FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT
            ) $partition;
            ALTER SEQUENCE access_events_id_seq OWNED BY access_events.id;
            CREATE TRIGGER immutable_access_events BEFORE UPDATE OR DELETE OR TRUNCATE
                ON access_events FOR EACH STATEMENT EXECUTE FUNCTION deny_access_event_changes();
            SQL);
    }

    private function finish(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO access_events SELECT * FROM access_events_previous;
            DO $$
            BEGIN
                IF (SELECT count(*) FROM access_events_previous) <> (SELECT count(*) FROM access_events)
                   OR EXISTS (SELECT * FROM access_events_previous EXCEPT ALL SELECT * FROM access_events) THEN
                    RAISE EXCEPTION 'La copia de la bitácora no coincide con el original';
                END IF;
            END $$;
            DROP TABLE access_events_previous;
            ALTER TABLE access_events RENAME CONSTRAINT access_events_rebuild_key TO access_events_pkey;
            CREATE INDEX access_events_actor_user_id_id_index ON access_events(actor_user_id, id);
            CREATE INDEX access_events_patient_id_id_index ON access_events(patient_id, id);
            CREATE INDEX access_events_site_id_id_index ON access_events(site_id, id);
            CREATE INDEX access_events_occurred_at_index ON access_events(occurred_at);
            SQL);
    }
};
