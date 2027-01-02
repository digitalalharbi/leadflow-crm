#!/usr/bin/env bash
# The API's nginx must find the backend after a deploy recreates it on another address (the 502 outage of 2027-01-02).
# Starts nginx with docker/nginx/api.conf, moves the backend to a new address, and requires an answer both times.
# php-fpm has no application here, so "answered" is its own 404; an nginx that cannot reach it says 502 or 504.
set -Eeuo pipefail
cd "$(dirname "$0")/../.."

NET=api-conf-check; API=api-conf-check-nginx; BACKEND=api-conf-check-backend; PORT=8091
cleanup() { docker rm -f "$API" "$BACKEND" >/dev/null 2>&1 || true; docker network rm "$NET" >/dev/null 2>&1 || true; }
trap cleanup EXIT
cleanup

backend_at() {
  docker rm -f "$BACKEND" >/dev/null 2>&1 || true
  docker run -d --name "$BACKEND" --network "$NET" --ip "$1" --network-alias leadflow-backend php:8.4-fpm-alpine >/dev/null
}

expect_answer() {
  local code=000
  for _ in $(seq 1 15); do
    code=$(curl -s -m 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:${PORT}/api/health" || true)
    [ "$code" = 404 ] && { echo "ok    $1"; return 0; }
    sleep 1
  done
  echo "FAIL  $1: last status $code" >&2
  docker logs --tail=20 "$API" >&2
  return 1
}

docker network create --subnet 172.31.251.0/24 "$NET" >/dev/null
backend_at 172.31.251.10
docker run -d --name "$API" --network "$NET" --ip 172.31.251.20 -p "127.0.0.1:${PORT}:80" \
  -v "$PWD/docker/nginx/api.conf:/etc/nginx/conf.d/default.conf:ro" nginx:1.27-alpine >/dev/null
docker exec "$API" nginx -t
expect_answer "the API answers through the backend"
backend_at 172.31.251.30
expect_answer "the API still answers after the backend moved to another address"
