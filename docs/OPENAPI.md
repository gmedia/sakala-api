# OpenAPI Documentation

Sakala API menggunakan Scramble untuk menghasilkan spesifikasi OpenAPI 3.1 dari source code Laravel. Kontrak utama tetap berada di route, Form Request, return type, dan API Resource; jangan memelihara spesifikasi terpisah yang mudah tertinggal.

## Endpoint Dokumentasi

- `/docs/api`: UI dokumentasi interaktif.
- `/docs/api.json`: spesifikasi OpenAPI dalam JSON.

Scramble mengizinkan akses otomatis pada environment `local`. Pada staging atau production, akses hanya diizinkan ketika `SCRAMBLE_ENABLED=true`. Spesifikasi tidak boleh berisi token, credential, contoh secret, atau detail infrastruktur internal.

## Workflow

```bash
composer docs:analyse
composer docs:export
```

`docs:analyse` gagal jika Scramble menemukan masalah saat menginfer kontrak. `docs:export` menulis `api.json` untuk inspeksi atau tooling lain; file tersebut diabaikan Git.

## Menambah Endpoint

1. Definisikan named route pada grup versi dan domain yang benar.
2. Gunakan Form Request jika endpoint menerima input.
3. Berikan return type eksplisit pada controller.
4. Kembalikan API Resource untuk response sukses.
5. Tambahkan ringkasan singkat pada docblock controller jika nama method belum cukup menjelaskan operasi.
6. Tambahkan feature test untuk status, struktur response, validation failure, dan authorization failure yang relevan.
7. Jalankan `composer check` dan periksa `/docs/api`.

Jangan menambahkan annotation untuk field yang sudah dapat diinfer dari validation rule atau Resource. Annotation manual hanya dipakai untuk semantik yang memang tidak tersedia di source code.

## Tipe dan Status

Console men-generate tipe TypeScript dari dokumen ini, jadi field tanpa tipe menjadi `unknown` di sana.

- Status selain 200 cukup ditulis di `->response()->setStatusCode(201)`; Scramble membacanya. Jangan menulis `@scramble-return 202 ProjectResource`: Scramble membaca `202` sebagai tipe literal dan body-nya terdokumentasi sebagai angka. `@scramble-return` hanya untuk tipe body. Status yang dihitung saat runtime, seperti cancel deployment (200 atau 202), dideklarasikan dengan satu `#[Response]` per status.
- Enum di dalam array shape `@var` ditulis sebagai nama enum PHP-nya, bukan daftar literal, misalnya `@var list<array{status: ClassroomRosterRowStatus, issues: list<ClassroomRosterIssue>}>`. Scramble menjadikannya `$ref` ke skema enum, jadi case baru tidak tertinggal; daftar literal `'a'|'b'` pernah tertinggal satu nilai (`name_invalid`). `tests/Feature/Api/V1/Classroom/ClassroomOpenApiEnumTest.php` mencocokkan setiap skema enum di dokumen dengan case enum PHP-nya.
- Nilai yang tidak bisa diinfer, misalnya hasil `min()`, method yang mengembalikan `mixed`, atau `toISOString()` yang dideklarasikan nullable oleh Carbon walaupun kolomnya `NOT NULL`, diberi `/** @var ... */` di atas key-nya. Lebih baik lagi kalau sumbernya yang diberi tipe, misalnya `@property` model yang sesuai dengan migration.
- Exception dengan `code` stabil terdokumentasi kalau punya `ExceptionToResponseExtension` di `app/Support/Scramble` (terdaftar di `config/scramble.php`) dan controller-nya mencantumkan `@throws`. Contohnya `GITHUB_UNAVAILABLE` dan `GITHUB_RATE_LIMITED` (503) pada validasi repository, daftar branch publik, dan pembuatan deployment. Scramble hanya menyimpan satu response per status, jadi exception yang berbagi status dengan response lain, seperti `BUILD_RATE_LIMIT_EXCEEDED` (422) di samping error validasi, digabung oleh `MergeSameStatusResponsesExtension` menjadi satu response dengan body `anyOf`. Penggabungan itu hanya terjadi bila salah satu body punya `code`.
- `tests/Feature/OpenApiDocumentTypesTest.php` gagal kalau ada property tanpa tipe, dan memeriksa tipe beberapa field terhadap response nyata.
