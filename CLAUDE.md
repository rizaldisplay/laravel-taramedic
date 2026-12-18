@AGENTS.md

# Catatan khusus Claude

- Pengguna berkomunikasi dalam Bahasa Indonesia; balas dalam Bahasa Indonesia.
- Perintah yang menulis ke DB remote (`migrate`, `db:seed`, `tinker` dengan insert/update/delete) selalu dikonfirmasi ke pengguna dulu, dengan menyebut apa yang berubah. Jika izin ditolak, jangan mencari jalan memutar; berikan perintahnya kepada pengguna.
- Jangan membuat token JWT untuk memanggil API live. Verifikasi perilaku lewat test.
- Perubahan kontrak API (field, label enum, status code): cek pemakaiannya di frontend (`../../react-taramedic/Taramedic-Vite`) dan ubah kedua sisi.
- Sebelum menyatakan selesai: `php artisan test` (seluruh suite) dan `vendor/bin/pint --dirty`.
- Jangan commit kecuali diminta.
