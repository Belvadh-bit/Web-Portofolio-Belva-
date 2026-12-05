<?php
// Isi data dari panel InfinityFree (menu "MySQL Databases").
// File ini TIDAK menampilkan apa-apa kalau dibuka di browser.
return [
  'db_host' => 'sqlXXX.infinityfree.com',   // MySQL Hostname
  'db_name' => 'if0_XXXXXXXX_portfolio',    // nama database
  'db_user' => 'if0_XXXXXXXX',              // MySQL Username
  'db_pass' => 'ISI_PASSWORD_DATABASE',     // password akun hosting / database

  // Password untuk login sebagai pemilik (membalas & menghapus pesan di Guestbook).
  // WAJIB diganti. Selama masih "change-me", fitur login pemilik dimatikan.
  'admin_password' => 'change-me',

  // Teks acak bebas (dipakai untuk menyamarkan IP pengunjung). Ganti dengan apa saja.
  'salt' => 'ganti-dengan-teks-acak-apa-saja',
];
