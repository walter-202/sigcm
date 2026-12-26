#!/usr/bin/env bash
# Solo CI. Se crea un clúster vacío, sin puertos, volúmenes persistentes ni acceso a otras bases.
set -euo pipefail
umask 077
step="${1:?Indica origen o destino}"
dir="${2:?Indica un directorio temporal del ensayo}"
[[ $step == origen || $step == destino ]]
if [[ $step == origen ]]; then
    mkdir "$dir"
else
    # Verificar el canal de transferencia antes de interpretar el archivo.
    [[ "${EXPECTED_DUMP:?}" == "$(sha256sum "$dir/synthetic.dump" | cut -d' ' -f1)" ]]
fi
export POSTGRES_PASSWORD="$(openssl rand -hex 32)"
pg=$(docker run --rm -d --network none --tmpfs /var/lib/postgresql/data \
    -e POSTGRES_PASSWORD -e POSTGRES_DB=recovery_test postgres:17-alpine)
trap 'docker rm -fv "$pg" >/dev/null || true' EXIT
for _ in {1..30}; do
    if docker exec "$pg" pg_isready -h 127.0.0.1 -U postgres -d recovery_test >/dev/null; then break; fi
    sleep 1
done
run_pg() {
    docker exec -i "$pg" "$@" -U postgres -d recovery_test
}
query() {
    run_pg psql -XAtq -v ON_ERROR_STOP=1
}
cluster=$(query <<<"SELECT system_identifier FROM pg_control_system()")
[[ $cluster =~ ^[0-9]+$ ]]
if [[ $step == origen ]]; then
    # La entrada es exclusivamente el esquema del contenedor de ensayo recién migrado.
    run_pg pg_restore --single-transaction --no-owner --no-privileges
    printf 'SIGCM QA %s\n' "$(openssl rand -hex 24)" >"$dir/synthetic.txt"
    hash=$(sha256sum "$dir/synthetic.txt" | cut -d' ' -f1)
    size=$(stat -c%s "$dir/synthetic.txt")
    query <<SQL
INSERT INTO users(name,email,password,is_active) VALUES ('QA','qa@example.invalid','!',false);
INSERT INTO patients(first_names,last_names,document_type,document_number,phone) VALUES ('QA','Sintético','PASAPORTE','QAORIGEN','+12025550101');
INSERT INTO clinical_documents(patient_id,uploaded_by_user_id,document_type,storage_disk,storage_path,mime_type,sha256,size_bytes)
VALUES (1,1,'qa','local','clinical-documents/synthetic.txt','text/plain','$hash',$size);
SQL
    run_pg pg_dump -Fc --no-owner --no-privileges >"$dir/synthetic.dump"
    echo "dump=$(sha256sum "$dir/synthetic.dump" | cut -d' ' -f1)"
    echo "cluster=$cluster"
    exit 0
fi

[[ $cluster != "${SOURCE_CLUSTER:?}" ]]
run_pg pg_restore --single-transaction --no-owner --no-privileges <"$dir/synthetic.dump"
query < sql/03_rol_aplicacion_minimos_privilegios.sql
# Leer con el rol limitado y verificar el objeto contra el registro restaurado.
record=$(query <<'SQL'
SET ROLE sigcm_app;
SELECT d.storage_path, d.sha256, d.size_bytes
FROM clinical_documents d JOIN patients p ON p.id=d.patient_id JOIN users u ON u.id=d.uploaded_by_user_id
WHERE NOT has_schema_privilege(current_user,'public','CREATE') AND NOT u.is_active
AND p.first_names='QA' AND d.storage_disk='local';
SQL
)
hash=$(sha256sum "$dir/synthetic.txt" | cut -d' ' -f1)
size=$(stat -c%s "$dir/synthetic.txt")
[[ $record == "clinical-documents/synthetic.txt|$hash|$size" ]]
# Probar una escritura y la secuencia después del punto de recuperación.
next=$(query <<'SQL'
SET ROLE sigcm_app;
INSERT INTO patients(first_names,last_names,document_type,document_number,phone) VALUES ('QA','Posterior','PASAPORTE','QADESTINO','+12025550102') RETURNING id;
SQL
)
[[ $next == 2 ]]
echo "Recuperación sintética verificada en otro clúster con rol limitado, adjunto y secuencia."
