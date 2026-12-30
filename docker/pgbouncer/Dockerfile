FROM alpine:3.25

RUN apk add --no-cache pgbouncer

COPY pgbouncer.ini /etc/pgbouncer/pgbouncer.ini

USER nobody

CMD ["pgbouncer", "/etc/pgbouncer/pgbouncer.ini"]
