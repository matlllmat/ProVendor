# ProVendor Demo Guide

This folder runs ProVendor locally for a one-time presentation and exposes **only** the ProVendor app over a temporary HTTPS link using a Cloudflare quick tunnel.

## 1. Prerequisites
1. **XAMPP** installed with **MySQL** ready (`127.0.0.1:3306`). Apache does **not** need to be running.
2. **Cloudflare Tunnel (`cloudflared`)** installed:
   ```powershell
   winget install --id Cloudflare.cloudflared
   cloudflared --version
   ```
3. **Python** dependencies installed (either `python\.venv` or system `python` with `flask`, `prophet`, `pandas`, `pymysql`, etc.).

## 2. Start the Demo
1. Open the **XAMPP Control Panel** and start **MySQL** only.
2. Double-click `demo\start_demo.bat` (or run it from a terminal).
3. Three windows open:
   - **ProVendor Flask** (`127.0.0.1:5000`)
   - **ProVendor PHP** (`127.0.0.1:8080`)
   - **ProVendor Cloudflare Tunnel**
4. Wait ~5 seconds for Flask and `cloudflared` to start.
5. Copy the `https://....trycloudflare.com` URL printed in the **ProVendor Cloudflare Tunnel** window.
6. Local fallback URL (if Wi-Fi or the tunnel drops): `http://localhost:8080`.

## 3. Quick Verification Before Presenting
- Open `http://localhost:8080` on the laptop, log in with your demo account, open Dashboard, Forecast (calendar + graph), and run one forecast.
- Open the `https://....trycloudflare.com` link on a phone using **mobile data** (not the same Wi-Fi) to confirm external HTTPS access works.

## 4. Troubleshooting
- **"Start MySQL in the XAMPP control panel"**: MySQL is not listening on `127.0.0.1:3306`. Start MySQL in XAMPP and re-run `start_demo.bat`.
- **Forecast fails / Flask error**: Check the **ProVendor Flask** window for errors, and confirm `http://127.0.0.1:5000/health` returns `{"status":"ok"}`.
- **Tunnel URL stops loading**: Check your internet connection or switch to the local fallback `http://localhost:8080` (or the backup screen recording).

## 5. Stop After the Demo
- Run `demo\stop_demo.bat`. It selectively stops only the `php.exe` (`demo\router.php`), `python.exe` (`python\app.py`), and `cloudflared.exe` (`127.0.0.1:8080`) processes started for the demo.
- Once `cloudflared` stops, the public `trycloudflare.com` link immediately stops working.

---

## Optional Alternative: XAMPP Apache VirtualHost on Port 8081 (if `php -S` feels slow)
`php -S` handles one request at a time. If the Forecast page feels slow during your dry run, you can use Apache on port `8081` **scoped only to ProVendor** (never expose Apache's default port 80 / `/phpmyadmin`):

1. In `C:\xampp\apache\conf\extra\httpd-vhosts.conf`, add `Listen 8081` and:
   ```apache
   <VirtualHost 127.0.0.1:8081>
       DocumentRoot "C:/xampp/htdocs/ProVendor"
       SetEnv PROVENDOR_ENV_FILE "C:/xampp/htdocs/ProVendor/demo/demo.env"
       <Directory "C:/xampp/htdocs/ProVendor">
           Require all granted
           Options -Indexes
           AllowOverride None
       </Directory>
       <LocationMatch "^/(\.|config|includes|cli|python|creds|tests|docs|uploads|queries|vendor|deploy|demo|notes)">
           Require all denied
       </LocationMatch>
       <FilesMatch "(\.(sql|log|md|lock)|^composer\.|^AGENTS\.md$|^CLAUDE\.md$)">
           Require all denied
       </FilesMatch>
   </VirtualHost>
   ```
2. Start Apache + MySQL in XAMPP, then point the tunnel at `8081`:
   ```powershell
   cloudflared tunnel --url http://127.0.0.1:8081
   ```
