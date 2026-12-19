# RustDesk Server Setup on EC2 (Manual Steps)

This document describes the manual steps to host `rustdesk-server` (`hbbs` ID/rendezvous server + `hbbr` relay server) on the existing EC2 instance (`deicemonitoring.duckdns.org`). Do not run these commands against production without confirming maintenance window and security group rules.

---

## 1. AWS EC2 Security Group Inbound Rules

Open the following inbound ports on the EC2 Security Group:

| Protocol | Port(s) | Purpose |
| :--- | :--- | :--- |
| **TCP** | `21115` | NAT type test (`hbbs`) |
| **TCP** | `21116` | ID registration & heartbeat (`hbbs`) |
| **UDP** | `21116` | Hole punching / P2P connection (`hbbs`) |
| **TCP** | `21117` | Relay server (`hbbr`) |
| **TCP** | `21118` | Web client / WebSocket support (`hbbs`) |
| **TCP** | `21119` | Web client / WebSocket relay (`hbbr`) |

---

## 2. Download & Install `rustdesk-server` Binaries

SSH into the EC2 instance (`/var/www/Device-Monitoring` host) and download the latest Linux release from `rustdesk/rustdesk-server`:

```bash
sudo mkdir -p /opt/rustdesk
cd /opt/rustdesk

# Replace <VERSION> with the latest release tag (e.g. 1.1.14) and arch (x86_64 or aarch64)
curl -LO https://github.com/rustdesk/rustdesk-server/releases/latest/download/rustdesk-server-linux-amd64.zip
sudo apt-get update && sudo apt-get install -y unzip
sudo unzip -o rustdesk-server-linux-amd64.zip -d /opt/rustdesk
sudo chmod +x /opt/rustdesk/amd64/hbbs /opt/rustdesk/amd64/hbbr
```

*(Note: verify the extracted subfolder path, e.g. `/opt/rustdesk/amd64/` or `/opt/rustdesk/`, before creating the systemd units.)*

---

## 3. Create `systemd` Services (`hbbs` and `hbbr`)

### `/etc/systemd/system/rustdesk-hbbr.service`

```ini
[Unit]
Description=RustDesk Relay Server (hbbr)
After=network.target

[Service]
Type=simple
WorkingDirectory=/opt/rustdesk
ExecStart=/opt/rustdesk/amd64/hbbr
Restart=always
RestartSec=5
User=root

[Install]
WantedBy=multi-user.target
```

### `/etc/systemd/system/rustdesk-hbbs.service`

Use `deicemonitoring.duckdns.org` as the public ID/relay address:

```ini
[Unit]
Description=RustDesk ID/Rendezvous Server (hbbs)
After=network.target rustdesk-hbbr.service

[Service]
Type=simple
WorkingDirectory=/opt/rustdesk
ExecStart=/opt/rustdesk/amd64/hbbs -r deicemonitoring.duckdns.org:21117
Restart=always
RestartSec=5
User=root

[Install]
WantedBy=multi-user.target
```

Enable and start both services:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now rustdesk-hbbr
sudo systemctl enable --now rustdesk-hbbs
sudo systemctl status rustdesk-hbbr rustdesk-hbbs
```

On first start, `hbbs` generates `id_ed25519` and `id_ed25519.pub` in `/opt/rustdesk`.

---

## 4. Client Configuration (Admin & Android PoC)

1. **Public Key (optional key enforcement):** Copy the contents of `/opt/rustdesk/id_ed25519.pub`.
2. **Admin RustDesk Client & Android Honor Pad 9 RustDesk App:**
   - **ID Server:** `deicemonitoring.duckdns.org`
   - **Relay Server:** `deicemonitoring.duckdns.org`
   - **Key:** *(contents of `id_ed25519.pub`, if `-k _` is enabled on `hbbs`/`hbbr`)*
3. **Laravel `.env` (optional):**
   ```env
   RUSTDESK_SERVER_HOST=deicemonitoring.duckdns.org
   REMOTE_CONTROL_APPROVAL_TIMEOUT=120
   ```
4. Run database migrations on the server:
   ```bash
   cd /var/www/Device-Monitoring
   php artisan migrate
   ```
