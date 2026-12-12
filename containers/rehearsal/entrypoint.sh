#!/bin/sh
# target: sshd, the cron-like runner and Apache. operator: waits to be used.
set -eu

case "${1:-target}" in
operator)
    exec sleep infinity
    ;;
target)
    mkdir -p /run/sshd

    # The mail server by a name the application's mail check accepts (it
    # refuses this machine's own address as a catcher); it is the rehearsal's
    # Mailpit, which sends nothing anywhere.
    grep -q smtp.rehearsal-mail.net /etc/hosts || echo '127.0.0.1 smtp.rehearsal-mail.net' >> /etc/hosts

    # The operator's key, once the rehearsal has made it (shared volume).
    (
        while [ ! -f /rehearsal/operator.pub ]; do sleep 1; done
        install -d -o u100 -g u100 -m 0700 /home/u100/.ssh
        install -o u100 -g u100 -m 0600 /rehearsal/operator.pub /home/u100/.ssh/authorized_keys
    ) &

    # Cron as on the host: one entry, every minute, as the account's user.
    (
        while :; do
            sleep "${CRON_EVERY:-60}"
            if [ -f /home/u100/apps/staging/cron.php ]; then
                su u100 -s /bin/sh -c '/opt/alt/php84/usr/bin/php /home/u100/apps/staging/cron.php' >/dev/null 2>&1 || true
            fi
        done
    ) &

    /usr/sbin/sshd -e
    exec apache2-foreground
    ;;
esac
