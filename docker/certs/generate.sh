#!/bin/sh
# Creates throwaway TLS certificates for the development databases, keeping existing ones.
# DEVELOPMENT ONLY. The files live in a Docker volume, never in the repository.
set -eu
cd /certs

# Usage: authority <name> <subject>
authority() {
    if [ ! -f "$1.pem" ]; then
        openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=$2" -keyout "$1.key" -out "$1.pem"
    fi
}

# Usage: issue <name> <authority> <owner uid of the key>
issue() {
    if [ ! -f "$1.pem" ]; then
        openssl req -newkey rsa:2048 -nodes -subj "/CN=$1" -keyout "$1.key" -out "$1.csr"
        printf 'subjectAltName=DNS:%s\n' "$1" > "$1.ext"
        openssl x509 -req -days 3650 -in "$1.csr" -CA "$2.pem" -CAkey "$2.key" -CAcreateserial \
            -extfile "$1.ext" -out "$1.pem"
    fi

    chown "$3" "$1.key"
    chmod 600 "$1.key"
}

authority ca "Audit Kit development CA"
# Not trusted by the databases, to test that verification fails.
authority other-ca "Audit Kit unrelated CA"

issue mysql ca 999
issue postgres ca 70
issue client ca "$CLIENT_KEY_OWNER"
issue untrusted-client other-ca "$CLIENT_KEY_OWNER"

chmod 644 ./*.pem
