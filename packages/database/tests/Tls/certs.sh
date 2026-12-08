#!/usr/bin/env sh
# Writes a throwaway certificate authority and server certificates for the TLS tests into ./certs.
# Test-only: the keys are unencrypted and readable by the database containers. Never use them elsewhere.
set -eu

cd "$(dirname "$0")"
mkdir -p certs
cd certs

days=825

# ca: signs both server certificates, the one the tests trust. rogue-ca: trusted by nobody.
for ca in ca rogue-ca; do
    openssl req -x509 -new -nodes -newkey rsa:2048 -sha256 -days "$days" \
        -subj "/CN=plumber test ${ca}" \
        -addext 'basicConstraints=critical,CA:TRUE' \
        -addext 'keyUsage=critical,keyCertSign,cRLSign' \
        -keyout "${ca}.key" -out "${ca}.crt" 2>/dev/null
done

# server <name> <subjectAltName>: a server certificate signed by ca.
server() {
    openssl req -new -nodes -newkey rsa:2048 -subj "/CN=$1" -keyout "$1.key" -out "$1.csr" 2>/dev/null
    printf 'subjectAltName=%s\nbasicConstraints=CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n' "$2" > "$1.ext"
    openssl x509 -req -sha256 -days "$days" -in "$1.csr" -CA ca.crt -CAkey ca.key -CAcreateserial \
        -extfile "$1.ext" -out "$1.crt" 2>/dev/null
    rm "$1.csr" "$1.ext"
}

# MariaDB is reached at 127.0.0.1 (pdo_mysql takes "localhost" for the Unix socket).
server mariadb 'IP:127.0.0.1'
# PostgreSQL's certificate names localhost only, so verify-full against 127.0.0.1 must fail.
server postgres 'DNS:localhost'

# The containers read the keys as their own users; the files are throwaway test keys.
chmod 644 ./*.key
rm -f ca.srl
echo "certificates written to $(pwd)"
