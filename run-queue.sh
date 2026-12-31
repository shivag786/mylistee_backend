#!/bin/bash
# The server's cron calls this file every minute. It runs only what is listed here;
# the full scheduler (routes/console.php) is not switched on with it.
cd "$(dirname "$0")" || exit 1
PHP="${LISTEE_PHP:-/opt/alt/php83/usr/bin/php}"

# Every ten minutes.
if [ $((10#$(date +%M) % 10)) -eq 0 ]; then
  "$PHP" artisan offers:remind > /dev/null
  "$PHP" artisan payouts:sync > /dev/null
fi
exit 0
