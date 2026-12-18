#!/usr/bin/env sh
# Makes a development certificate authority (CA), the certificate of the runtime and client certificates.
# Development and tests only: the production CA and the rotation of certificates are not part of this script.
#
#   ./bin/dev-certificates.sh <folder> <client> [<client> ...]
#
# The folder must not hold a CA. It gets: ca.pem, ca.key, server.pem, server.key, and <client>.pem and
# <client>.key for each client name. The certificates are valid for 30 days.
# A name of the form host:<name> makes the server certificate of a merchant application with that host
# name (<name>.pem, <name>.key), for the delivery of events.
# The certificate of the runtime is also a client certificate: the platform presents it to a merchant
# application when it delivers an event.
# The folder holds private keys: it must be ignored by git (deploy/certificates is).
# The key of the runtime and the key of a host certificate are readable for each user, because the user of
# the container that reads them differs from the user of the host. The key of a client certificate and the
# key of the certificate authority are readable for the owner only.
set -eu

if [ "$#" -lt 2 ]; then
    echo "Usage: $0 <folder> <client> [<client> ...]" >&2
    exit 2
fi

FOLDER="$1"
shift
if [ -e "$FOLDER/ca.pem" ]; then
    echo "$FOLDER holds a certificate authority. Remove the folder to make a new one." >&2
    exit 1
fi
mkdir -p "$FOLDER"
FOLDER="$(realpath "$FOLDER")"

cd "$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
# "true" in place of the gate: the wrapper builds the tools image if it is missing. The image has OpenSSL.
GATE=true ./bin/pre-commit-check.sh >&2

docker run --rm --user "$(id -u):$(id -g)" --volume "$FOLDER:/tls" --workdir /tls \
    oxid-nova/quality-tools:tools-3-php8.4 sh -euc '
        key() { openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:prime256v1 -out "$1" 2>/dev/null; }
        # sign <name> <subject> <extensions>
        sign() {
            key "$1.key"
            openssl req -new -key "$1.key" -subj "$2" -out request.csr
            printf "%s\n" "$3" > extensions.cnf
            openssl x509 -req -in request.csr -CA ca.pem -CAkey ca.key -CAcreateserial -days 30 \
                -extfile extensions.cnf -out "$1.pem" 2>/dev/null
        }
        key ca.key
        openssl req -x509 -new -key ca.key -subj "/CN=oxid-nova development CA" -days 30 -out ca.pem
        names="DNS:localhost,IP:127.0.0.1,DNS:runtime-mysql,DNS:runtime-postgresql"
        usage="extendedKeyUsage=serverAuth,clientAuth"
        sign server "/CN=platform-runtime" "$(printf "subjectAltName=%s\n%s" "$names" "$usage")"
        for client in "$@"; do
            case "$client" in
                host:*)
                    host="${client#host:}"
                    sign "$host" "/CN=$host" "$(printf "subjectAltName=DNS:%s\nextendedKeyUsage=serverAuth" "$host")"
                    ;;
                *) sign "$client" "/CN=$client" "extendedKeyUsage=clientAuth" ;;
            esac
        done
        rm -f request.csr extensions.cnf ca.srl
        chmod 644 ./*.pem
        chmod 600 ./*.key
        chmod 644 server.key
        for client in "$@"; do
            case "$client" in host:*) chmod 644 "${client#host:}.key" ;; esac
        done
    ' sh "$@"

echo "Certificates in $FOLDER: ca server $*"
