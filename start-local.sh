#!/bin/bash
# Start CourierFlow locally on macOS with XAMPP.
# Usage (from the project folder):  ./start-local.sh
# Before running: open XAMPP (manager-osx) and start "MySQL Database".
cd "$(dirname "$0")" || exit 1
X=/Applications/XAMPP/xamppfiles
PHP="$X/bin/php"
MYSQL="$X/bin/mysql -h 127.0.0.1 -P 3306 -u ${DB_USER:-root}"
[ -n "$DB_PASSWORD" ] && MYSQL="$MYSQL -p$DB_PASSWORD"

if ! $MYSQL -e "SELECT 1" >/dev/null 2>&1; then
  echo "MySQL is not running. Opening XAMPP: click 'Manage Servers', select 'MySQL Database', click Start, then run this script again."
  open "$X/manager-osx.app"
  exit 1
fi

if [ "$($MYSQL -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='courierflow' AND table_name='users'")" != "1" ]; then
  echo "Importing database (first run)..."
  $MYSQL < database/schema.sql && $MYSQL < database/seed_logistics.sql || { echo "Database import failed."; exit 1; }
fi

if lsof -nP -iTCP:8000 -sTCP:LISTEN >/dev/null 2>&1; then
  echo "Port 8000 is already in use (maybe the app is already running). Stop it with Ctrl+C in its terminal, or close that terminal."
  exit 1
fi

echo ""
echo "App running. Open one of these in your browser:"
echo "  Client:  http://localhost:8000/__dev/login?email=client@client.demo"
echo "  Courier: http://localhost:8000/__dev/login?email=courier@courier.demo"
echo "  Admin:   http://localhost:8000/__dev/login?email=admin@admin.demo"
echo "Press Ctrl+C to stop."
exec "$PHP" -S localhost:8000 tests/dev_server.php
