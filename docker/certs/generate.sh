#!/bin/sh
# Creates throwaway TLS certificates for the development databases.
# DEVELOPMENT ONLY. The files live in a Docker volume, never in the repository.
set -eu
cd /certs

if [ -f complete ]; then
    exit 0
fi

openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=Audit Kit development CA" \
    -keyout ca.key -out ca.pem

# A CA that signed nothing, to test that verification fails.
openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=Audit Kit unrelated CA" \
    -keyout other-ca.key -out other-ca.pem

# Usage: issue <service name> <owner uid of the key>
issue() {
    openssl req -newkey rsa:2048 -nodes -subj "/CN=$1" -keyout "$1.key" -out "$1.csr"
    printf 'subjectAltName=DNS:%s\n' "$1" > "$1.ext"
    openssl x509 -req -days 3650 -in "$1.csr" -CA ca.pem -CAkey ca.key -CAcreateserial \
        -extfile "$1.ext" -out "$1.pem"
    chown "$2" "$1.key"
    chmod 600 "$1.key"
}

issue mysql 999
issue postgres 70

chmod 644 ./*.pem
touch complete
