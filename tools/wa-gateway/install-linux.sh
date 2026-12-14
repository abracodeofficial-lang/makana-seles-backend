#!/usr/bin/env bash
# تركيب برنامج واتساب مكانة على سيرفر Linux (Ubuntu) — مثلاً Oracle Cloud المجاني
# الاستعمال (من جوا مجلد makana-whatsapp بعد فك الضغط):
#     bash install-linux.sh
# بيركّب Node، بيجهّز البرنامج، وبيخليه خدمة دائمة بتقوم لحالها بعد أي إعادة تشغيل.
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"
SERVICE=makana-whatsapp
say() { echo -e "\n\033[1;32m▶ $*\033[0m"; }

if [ ! -f "$DIR/config.json" ]; then
  echo "❌ ملف config.json مش موجود — نزّل البرنامج من جديد من صفحة \"رسائل واتساب\" بالنظام وفكّه هون."
  exit 1
fi

# السيرفرات الصغيرة (1GB) بتحتاج ذاكرة إضافية وقت التركيب
if [ "$(free -m | awk '/^Mem:/{print $2}')" -lt 2000 ] && ! swapon --show | grep -q .; then
  say "إضافة ذاكرة احتياطية (swap 2GB)"
  sudo fallocate -l 2G /swapfile || sudo dd if=/dev/zero of=/swapfile bs=1M count=2048
  sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
  grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab >/dev/null
fi

NODE_MAJOR=0
command -v node >/dev/null && NODE_MAJOR="$(node -v | sed 's/^v//' | cut -d. -f1)"
if [ "$NODE_MAJOR" -lt 20 ]; then
  say "تركيب Node.js 22"
  sudo apt-get update -y
  sudo apt-get install -y ca-certificates curl unzip
  curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
  sudo apt-get install -y nodejs
fi
echo "Node: $(node -v)"

say "تنزيل مكتبات البرنامج"
cd "$DIR"
rm -rf node_modules
npm install --omit=dev --no-audit --no-fund

say "تشغيل البرنامج كخدمة دائمة"
sudo tee /etc/systemd/system/$SERVICE.service >/dev/null <<EOF
[Unit]
Description=Makana WhatsApp gateway
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=$(id -un)
WorkingDirectory=$DIR
ExecStart=$(command -v node) $DIR/index.js
Restart=always
RestartSec=10
Environment=NODE_ENV=production

[Install]
WantedBy=multi-user.target
EOF
sudo systemctl daemon-reload
sudo systemctl enable --now $SERVICE
sleep 5
sudo systemctl --no-pager --lines=15 status $SERVICE || true

cat <<'EOF'

✅ خلص التركيب.
  • افتح بالنظام: صفحة "رسائل واتساب" ← رح يطلع كود QR، امسحه من الواتساب (الأجهزة المرتبطة).
  • سجل البرنامج:      sudo journalctl -u makana-whatsapp -f
  • إعادة تشغيل:       sudo systemctl restart makana-whatsapp
  • إيقاف:              sudo systemctl stop makana-whatsapp
EOF
