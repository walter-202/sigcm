#!/usr/bin/env bash
# Ensaya una imagen local en una red aislada. Solo se crean recursos desechables.
set -euo pipefail
image="${1:?Indica la imagen de SIGCM que vas a comprobar}"
name="sigcm-test-$(openssl rand -hex 8)"
ids=()
cleanup() {
    if (( ${#ids[@]} )); then docker rm -fv "${ids[@]}" >/dev/null || true; fi
    docker network rm "$name" >/dev/null || true
}
docker network create --internal "$name" >/dev/null
trap cleanup EXIT

POSTGRES_PASSWORD=$(openssl rand -hex 32)
APP_KEY="base64:$(openssl rand -base64 32)"
export POSTGRES_PASSWORD APP_KEY
export DB_PASSWORD="$POSTGRES_PASSWORD" DB_HOST="$name-db" DB_USERNAME=postgres
pg=$(docker run --rm -d --network "$name" --name "$DB_HOST" --tmpfs /var/lib/postgresql/data \
    -e POSTGRES_PASSWORD -e POSTGRES_DB=smoke_test postgres:17-alpine)
ids+=("$pg")
for _ in {1..30}; do
    if docker exec "$pg" pg_isready -h 127.0.0.1 -U postgres -d smoke_test >/dev/null; then break; fi
    sleep 1
done
consulta_qa() {
    docker exec -i "$pg" psql -X -U postgres -d smoke_test -Atq -v ON_ERROR_STOP=1
}
aplicacion_qa() {
    docker run --network "$name" -e APP_KEY -e APP_ENV=production -e APP_DEBUG=false \
        -e DB_DATABASE=smoke_test -e DB_USERNAME -e DB_HOST -e DB_PORT=5432 -e DB_CONNECTION=pgsql \
        -e DB_PASSWORD -e MAIL_MAILER=array -e QUEUE_CONNECTION=database -e CACHE_STORE=database \
        -e SESSION_DRIVER=database "$@" "$image"
}
aplicacion_qa --rm -e SIGCM_ROLE=release
antes=$(consulta_qa <<<"SELECT count(*) FROM migrations")
test "$antes" -gt 0

# Rol de proceso sin DDL y separado del propietario que preparó la base.
DB_USERNAME=ensayo_web
DB_PASSWORD=$(openssl rand -hex 32)
consulta_qa <<SQL
CREATE ROLE ensayo_web LOGIN PASSWORD '$DB_PASSWORD';
GRANT USAGE ON SCHEMA public TO ensayo_web;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ensayo_web;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ensayo_web;
SQL
test "$(consulta_qa <<<"SELECT has_schema_privilege('ensayo_web','public','CREATE')")" = f
for role in web web worker scheduler; do
    id=$(aplicacion_qa -d -e SIGCM_ROLE="$role")
    ids+=("$id")
    for _ in {1..30}; do
        if docker exec "$id" /usr/local/bin/entrypoint.sh --healthcheck >/dev/null 2>&1; then break; fi
        sleep 1
    done
    docker exec "$id" /usr/local/bin/entrypoint.sh --healthcheck >/dev/null
    if [ "$role" = web ]; then
        test "$(docker exec "$id" curl -fsS --max-time 10 -o /dev/null -w "%{http_code}" http://127.0.0.1:10000/admin/login)" = 200
    fi
    echo "$role OK"
done
test "$(consulta_qa <<<"SELECT count(*) FROM migrations")" = "$antes"
echo "Preparación única verificada ($antes migraciones)."

# Solo transportar la estructura de smoke_test. El generador crea otra base vacía.
if [[ -n "${SIGCM_RECOVERY_DIR:-}" ]]; then
    docker exec "$pg" pg_dump -Fc -U postgres -d smoke_test --schema-only --no-owner --no-privileges \
        | bash docker/continuidad.sh origen "$SIGCM_RECOVERY_DIR" >"$SIGCM_RECOVERY_DIR.outputs"
fi
