# karyawati.com — Tanya AI

Situs tanya-jawab AI berbahasa Indonesia untuk karyawati dan pekerja.

- **Tampilan** (`index.html`, `style.css`, `app.js`, `config.js`) disajikan oleh **GitHub Pages** dari cabang `main` (domain di `CNAME`).
- **Backend** (`backend/chat.php`) berjalan di **hosting cPanel**, karena GitHub Pages hanya menyajikan berkas statis dan kunci API tidak boleh berada di repo publik.

## Memasang backend di cPanel

1. Buat subdomain `api.karyawati.com` di cPanel.
2. Unggah isi `karyawati-api.zip` (berisi `chat.php`, `.htaccess`, dan `vendor/`) ke folder subdomain tersebut, lalu ekstrak.
3. Salin `backend/karyawati-config.example.php` menjadi `karyawati-config.php` di folder rumah akun (di luar `public_html`), lalu isi kunci API.
4. Jika alamat backend berbeda, ubah `window.KARYAWATI_API` di `config.js`.

Untuk membangun `vendor/` sendiri: `cd backend && composer install --no-dev`.

## DNS untuk GitHub Pages

- `www` → CNAME ke `qviu.github.io`
- `karyawati.com` (apex) → A record ke 185.199.108.153, 185.199.109.153, 185.199.110.153, 185.199.111.153
- `api` → A record ke IP hosting cPanel
