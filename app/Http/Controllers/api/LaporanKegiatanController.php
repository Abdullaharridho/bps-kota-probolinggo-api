<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GoogleDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

class LaporanKegiatanController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $query = DB::table('tb_laporan_kegiatan as l')
            ->leftJoin('tb_penugasan as p', 'p.id', '=', 'l.penugasan_id')
            ->leftJoin('tb_translok_alokasi as ta', 'ta.id', '=', 'l.translok_alokasi_id')
            ->join('tb_kegiatan as k', function ($join) {
                $join->on('k.id', '=', DB::raw('COALESCE(p.kegiatan_id, ta.kegiatan_id)'));
            })
            ->join('users as u', 'u.id', '=', 'l.dilaporkan_oleh')
            ->select(
                'l.id',
                'l.penugasan_id',
                'l.translok_alokasi_id',
                DB::raw("IF(l.translok_alokasi_id IS NOT NULL, 'translok', 'reguler') as jenis_penugasan"),
                'l.catatan',
                'l.dilaporkan_oleh',
                'l.tanggal_laporan',
                'l.created_at',
                'l.updated_at',
                DB::raw('COALESCE(p.ditugaskan_kepada, ta.pegawai_id) as ditugaskan_kepada'),
                DB::raw('COALESCE(p.ditugaskan_oleh, ta.dialokasikan_oleh) as ditugaskan_oleh'),
                DB::raw('COALESCE(p.status, ta.status) as status_penugasan'),
                'k.id as kegiatan_id',
                'k.nama_kegiatan',
                DB::raw('COALESCE(ta.catatan, k.lokasi) as lokasi'),
                DB::raw('COALESCE(ta.tanggal_mulai, k.tanggal_mulai) as tanggal_mulai'),
                DB::raw('COALESCE(ta.tanggal_selesai, k.tanggal_selesai) as tanggal_selesai'),
                'k.status as status_kegiatan',
                'u.name as nama_pelapor'
            );

        $this->terapkanHakAkses($query, $user);

        if ($request->filled('kegiatan_id')) {
            $query->where('k.id', $request->kegiatan_id);
        }

        if ($request->filled('penugasan_id')) {
            $query->where('l.penugasan_id', $request->penugasan_id);
        }

        if ($request->filled('translok_alokasi_id')) {
            $query->where('l.translok_alokasi_id', $request->translok_alokasi_id);
        }

        $laporan = $query
            ->orderByDesc('l.tanggal_laporan')
            ->get();

        foreach ($laporan as $item) {
            $item->dokumen = $this->getDokumen($item->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Daftar laporan kegiatan berhasil diambil.',
            'data' => $laporan
        ]);
    }

    public function show(Request $request, $id)
    {
        $user = $request->user();

        $query = DB::table('tb_laporan_kegiatan as l')
            ->leftJoin('tb_penugasan as p', 'p.id', '=', 'l.penugasan_id')
            ->leftJoin('tb_translok_alokasi as ta', 'ta.id', '=', 'l.translok_alokasi_id')
            ->join('tb_kegiatan as k', function ($join) {
                $join->on('k.id', '=', DB::raw('COALESCE(p.kegiatan_id, ta.kegiatan_id)'));
            })
            ->join('users as u', 'u.id', '=', 'l.dilaporkan_oleh')
            ->where('l.id', $id)
            ->select(
                'l.*',
                DB::raw("IF(l.translok_alokasi_id IS NOT NULL, 'translok', 'reguler') as jenis_penugasan"),
                DB::raw('COALESCE(p.ditugaskan_kepada, ta.pegawai_id) as ditugaskan_kepada'),
                DB::raw('COALESCE(p.ditugaskan_oleh, ta.dialokasikan_oleh) as ditugaskan_oleh'),
                DB::raw('COALESCE(p.status, ta.status) as status_penugasan'),
                'k.id as kegiatan_id',
                'k.tim_id',
                'k.nama_kegiatan',
                'k.uraian_kegiatan',
                DB::raw('COALESCE(ta.catatan, k.lokasi) as lokasi'),
                DB::raw('COALESCE(ta.tanggal_mulai, k.tanggal_mulai) as tanggal_mulai'),
                DB::raw('COALESCE(ta.tanggal_selesai, k.tanggal_selesai) as tanggal_selesai'),
                'k.volume_jam',
                'ta.volume as volume_translok',
                'k.jam_mulai',
                'k.jam_selesai',
                'k.status as status_kegiatan',
                'u.name as nama_pelapor'
            );

        $this->terapkanHakAkses($query, $user);

        $laporan = $query->first();

        if (!$laporan) {
            return response()->json([
                'success' => false,
                'message' => 'Laporan kegiatan tidak ditemukan.'
            ], 404);
        }

        $laporan->dokumen = $this->getDokumen($laporan->id);

        return response()->json([
            'success' => true,
            'message' => 'Detail laporan kegiatan berhasil diambil.',
            'data' => $laporan
        ]);
    }

    public function store(Request $request)
    {
        @set_time_limit(120);

        $user = $request->user();

        if ($user->role !== 'pegawai') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pegawai yang dapat mengisi laporan kegiatan.'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'penugasan_id' => [
                'nullable',
                'required_without:translok_alokasi_id',
                'integer',
                'exists:tb_penugasan,id'
            ],
            'translok_alokasi_id' => [
                'nullable',
                'required_without:penugasan_id',
                'integer',
                'exists:tb_translok_alokasi,id'
            ],
            'catatan' => ['required', 'string'],
            'dokumen' => ['required', 'array', 'min:1'],
            'dokumen.*.foto' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'dokumen.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'dokumen.*.longitude' => ['required', 'numeric', 'between:-180,180'],
        ], [
            'penugasan_id.required_without' => 'Penugasan atau alokasi translok wajib dipilih.',
            'penugasan_id.exists' => 'Penugasan tidak ditemukan.',
            'translok_alokasi_id.required_without' => 'Penugasan atau alokasi translok wajib dipilih.',
            'translok_alokasi_id.exists' => 'Data alokasi translok tidak ditemukan.',
            'catatan.required' => 'Catatan laporan wajib diisi.',
            'dokumen.required' => 'Dokumentasi foto wajib diunggah.',
            'dokumen.min' => 'Minimal unggah satu foto dokumentasi.',
            'dokumen.*.foto.required' => 'Foto dokumentasi wajib diunggah.',
            'dokumen.*.foto.image' => 'File harus berupa gambar.',
            'dokumen.*.foto.mimes' => 'Format gambar harus JPG, JPEG, PNG, atau WEBP.',
            'dokumen.*.foto.max' => 'Ukuran setiap foto maksimal 5 MB.',
            'dokumen.*.latitude.required' => 'Latitude wajib diisi.',
            'dokumen.*.latitude.numeric' => 'Latitude harus berupa angka.',
            'dokumen.*.latitude.between' => 'Nilai latitude tidak valid.',
            'dokumen.*.longitude.required' => 'Longitude wajib diisi.',
            'dokumen.*.longitude.numeric' => 'Longitude harus berupa angka.',
            'dokumen.*.longitude.between' => 'Nilai longitude tidak valid.',
        ]);

        if ($validator->fails()) {
            $firstError = $validator->errors()->first()
                ?? 'Validasi laporan kegiatan gagal.';

            return response()->json([
                'success' => false,
                'message' => $firstError,
                'errors' => $validator->errors()
            ], 422);
        }

        $validated = $validator->validated();
        $isTranslok = !empty($validated['translok_alokasi_id']);
        $uploadedFiles = [];

        try {
            // 1. Validasi awal sebelum upload Drive (hemat waktu & kuota jika tidak valid)
            if ($isTranslok) {
                $alokasiAwal = DB::table('tb_translok_alokasi')
                    ->where('id', $validated['translok_alokasi_id'])
                    ->first();

                if (!$alokasiAwal) {
                    throw ValidationException::withMessages([
                        'translok_alokasi_id' => ['Data alokasi translok tidak ditemukan.']
                    ]);
                }

                if ((int) $alokasiAwal->pegawai_id !== (int) $user->id) {
                    throw new AuthorizationException(
                        'Anda tidak berhak mengisi laporan alokasi translok ini.'
                    );
                }

                $laporanSudahAda = DB::table('tb_laporan_kegiatan')
                    ->where('translok_alokasi_id', $alokasiAwal->id)
                    ->first();

                if ($laporanSudahAda) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Laporan kegiatan dan dokumentasi berhasil disimpan.',
                        'data' => $this->getDetailLaporan($laporanSudahAda->id)
                    ], 201);
                }

                if (!in_array($alokasiAwal->status, ['draft', 'disetujui'], true)) {
                    throw ValidationException::withMessages([
                        'translok_alokasi_id' => ['Alokasi translok sudah selesai atau dibatalkan.']
                    ]);
                }
            } else {
                $penugasanAwal = DB::table('tb_penugasan')
                    ->where('id', $validated['penugasan_id'])
                    ->first();

                if (!$penugasanAwal) {
                    throw ValidationException::withMessages([
                        'penugasan_id' => ['Penugasan tidak ditemukan.']
                    ]);
                }

                if ((int) $penugasanAwal->ditugaskan_kepada !== (int) $user->id) {
                    throw new AuthorizationException(
                        'Anda tidak berhak mengisi laporan penugasan ini.'
                    );
                }

                $laporanSudahAda = DB::table('tb_laporan_kegiatan')
                    ->where('penugasan_id', $penugasanAwal->id)
                    ->first();

                if ($laporanSudahAda) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Laporan kegiatan dan dokumentasi berhasil disimpan.',
                        'data' => $this->getDetailLaporan($laporanSudahAda->id)
                    ], 201);
                }

                if ($penugasanAwal->status !== 'proses') {
                    throw ValidationException::withMessages([
                        'penugasan_id' => ['Penugasan tidak berada dalam status proses.']
                    ]);
                }
            }

            // 2. Upload semua foto ke Google Drive DI LUAR transaksi database
            $uploadedFiles = $this->uploadDokumenKeDrive($validated['dokumen']);

            // 3. Simpan ke database dalam transaksi singkat
            $result = DB::transaction(function () use (
                $user,
                $validated,
                $isTranslok,
                $uploadedFiles
            ) {
                $now = now();

                if ($isTranslok) {
                    $alokasi = DB::table('tb_translok_alokasi')
                        ->where('id', $validated['translok_alokasi_id'])
                        ->lockForUpdate()
                        ->first();

                    $laporanExisting = DB::table('tb_laporan_kegiatan')
                        ->where('translok_alokasi_id', $alokasi->id)
                        ->first();

                    if ($laporanExisting) {
                        return [
                            'id' => $laporanExisting->id,
                            'is_duplicate' => true
                        ];
                    }

                    $laporanId = DB::table('tb_laporan_kegiatan')
                        ->insertGetId([
                            'penugasan_id' => null,
                            'translok_alokasi_id' => $alokasi->id,
                            'catatan' => $validated['catatan'],
                            'dilaporkan_oleh' => $user->id,
                            'tanggal_laporan' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                    foreach ($uploadedFiles as $file) {
                        DB::table('tb_dokumen_kegiatan')->insert([
                            'laporan_kegiatan_id' => $laporanId,
                            'diunggah_oleh' => $user->id,
                            'nama_file' => $file['nama_file'],
                            'path_file' => $file['file_id'],
                            'mime_type' => $file['mime_type'],
                            'ukuran_file' => $file['ukuran_file'],
                            'latitude' => $file['latitude'],
                            'longitude' => $file['longitude'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    DB::table('tb_translok_alokasi')
                        ->where('id', $alokasi->id)
                        ->update([
                            'status' => 'selesai',
                            'updated_at' => $now,
                        ]);

                    $this->perbaruiStatusKegiatan($alokasi->kegiatan_id);

                    return [
                        'id' => $laporanId,
                        'is_duplicate' => false
                    ];
                } else {
                    $penugasan = DB::table('tb_penugasan')
                        ->where('id', $validated['penugasan_id'])
                        ->lockForUpdate()
                        ->first();

                    $laporanExisting = DB::table('tb_laporan_kegiatan')
                        ->where('penugasan_id', $penugasan->id)
                        ->first();

                    if ($laporanExisting) {
                        return [
                            'id' => $laporanExisting->id,
                            'is_duplicate' => true
                        ];
                    }

                    $laporanId = DB::table('tb_laporan_kegiatan')
                        ->insertGetId([
                            'penugasan_id' => $penugasan->id,
                            'translok_alokasi_id' => null,
                            'catatan' => $validated['catatan'],
                            'dilaporkan_oleh' => $user->id,
                            'tanggal_laporan' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                    foreach ($uploadedFiles as $file) {
                        DB::table('tb_dokumen_kegiatan')->insert([
                            'laporan_kegiatan_id' => $laporanId,
                            'diunggah_oleh' => $user->id,
                            'nama_file' => $file['nama_file'],
                            'path_file' => $file['file_id'],
                            'mime_type' => $file['mime_type'],
                            'ukuran_file' => $file['ukuran_file'],
                            'latitude' => $file['latitude'],
                            'longitude' => $file['longitude'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    DB::table('tb_penugasan')
                        ->where('id', $penugasan->id)
                        ->update([
                            'status' => 'selesai',
                            'updated_at' => $now,
                        ]);

                    $this->perbaruiStatusKegiatan($penugasan->kegiatan_id);

                    return [
                        'id' => $laporanId,
                        'is_duplicate' => false
                    ];
                }
            });

            if ($result['is_duplicate']) {
                $this->hapusDokumenDrive(array_column($uploadedFiles, 'file_id'));
            } else {
                $laporanId = $result['id'];
                app()->terminating(function () use ($laporanId) {
                    try {
                        $this->notifyKetuaTimLaporan($laporanId, 'tambah');
                    } catch (Throwable $e) {
                        report($e);
                    }
                });
            }

            return response()->json([
                'success' => true,
                'message' => 'Laporan kegiatan dan dokumentasi berhasil disimpan.',
                'data' => $this->getDetailLaporan($result['id'])
            ], 201);

        } catch (ValidationException $e) {
            $this->hapusDokumenDrive(array_column($uploadedFiles, 'file_id'));

            $firstError = collect($e->errors())->flatten()->first()
                ?? 'Validasi laporan kegiatan gagal.';

            return response()->json([
                'success' => false,
                'message' => $firstError,
                'errors' => $e->errors()
            ], 422);

        } catch (AuthorizationException $e) {
            $this->hapusDokumenDrive(array_column($uploadedFiles, 'file_id'));

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 403);

        } catch (Throwable $e) {
            $this->hapusDokumenDrive(array_column($uploadedFiles, 'file_id'));

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat menyimpan laporan kegiatan.'
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        @set_time_limit(120);

        $user = $request->user();

        if ($user->role !== 'pegawai') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pegawai yang dapat mengedit laporan kegiatan.'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'catatan' => ['required', 'string'],
            'dokumen' => ['sometimes', 'required', 'array', 'min:1'],
            'dokumen.*.foto' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'dokumen.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'dokumen.*.longitude' => ['required', 'numeric', 'between:-180,180'],
        ], [
            'catatan.required' => 'Catatan laporan wajib diisi.',
            'dokumen.min' => 'Minimal unggah satu foto dokumentasi.',
            'dokumen.*.foto.required' => 'Foto dokumentasi wajib diunggah.',
            'dokumen.*.foto.image' => 'File harus berupa gambar.',
            'dokumen.*.foto.mimes' => 'Format gambar harus JPG, JPEG, PNG, atau WEBP.',
            'dokumen.*.foto.max' => 'Ukuran setiap foto maksimal 5 MB.',
            'dokumen.*.latitude.required' => 'Latitude wajib diisi.',
            'dokumen.*.latitude.numeric' => 'Latitude harus berupa angka.',
            'dokumen.*.latitude.between' => 'Nilai latitude tidak valid.',
            'dokumen.*.longitude.required' => 'Longitude wajib diisi.',
            'dokumen.*.longitude.numeric' => 'Longitude harus berupa angka.',
            'dokumen.*.longitude.between' => 'Nilai longitude tidak valid.',
        ]);

        if ($validator->fails()) {
            $firstError = $validator->errors()->first()
                ?? 'Validasi laporan kegiatan gagal.';

            return response()->json([
                'success' => false,
                'message' => $firstError,
                'errors' => $validator->errors()
            ], 422);
        }

        $validated = $validator->validated();
        $uploadedFiles = [];
        $oldFilePaths = [];

        try {
            if (array_key_exists('dokumen', $validated)) {
                $uploadedFiles = $this->uploadDokumenKeDrive($validated['dokumen']);
            }

            DB::transaction(function () use (
                $user,
                $id,
                $validated,
                $uploadedFiles,
                &$oldFilePaths
            ) {
                $laporan = DB::table('tb_laporan_kegiatan')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$laporan) {
                    throw ValidationException::withMessages([
                        'laporan' => ['Laporan kegiatan tidak ditemukan.']
                    ]);
                }

                $isTranslok = !empty($laporan->translok_alokasi_id);
                $kegiatanId = null;

                if ($isTranslok) {
                    $alokasi = DB::table('tb_translok_alokasi')
                        ->where('id', $laporan->translok_alokasi_id)
                        ->lockForUpdate()
                        ->first();

                    if (!$alokasi) {
                        throw ValidationException::withMessages([
                            'laporan' => ['Data alokasi translok tidak ditemukan.']
                        ]);
                    }

                    if ((int) $alokasi->pegawai_id !== (int) $user->id) {
                        throw new AuthorizationException(
                            'Anda tidak berhak mengedit laporan ini.'
                        );
                    }

                    $kegiatanId = $alokasi->kegiatan_id;
                } else {
                    $penugasan = DB::table('tb_penugasan')
                        ->where('id', $laporan->penugasan_id)
                        ->lockForUpdate()
                        ->first();

                    if (!$penugasan) {
                        throw ValidationException::withMessages([
                            'laporan' => ['Penugasan tidak ditemukan.']
                        ]);
                    }

                    if ((int) $penugasan->ditugaskan_kepada !== (int) $user->id) {
                        throw new AuthorizationException(
                            'Anda tidak berhak mengedit laporan ini.'
                        );
                    }

                    $kegiatanId = $penugasan->kegiatan_id;
                }

                if ((int) $laporan->dilaporkan_oleh !== (int) $user->id) {
                    throw new AuthorizationException(
                        'Anda hanya dapat mengedit laporan yang Anda buat.'
                    );
                }

                $now = now();

                DB::table('tb_laporan_kegiatan')
                    ->where('id', $id)
                    ->update([
                        'catatan' => $validated['catatan'],
                        'updated_at' => $now,
                    ]);

                if (array_key_exists('dokumen', $validated)) {
                    $dokumenLama = DB::table('tb_dokumen_kegiatan')
                        ->where('laporan_kegiatan_id', $id)
                        ->get();

                    foreach ($dokumenLama as $item) {
                        $oldFilePaths[] = $item->path_file;
                    }

                    DB::table('tb_dokumen_kegiatan')
                        ->where('laporan_kegiatan_id', $id)
                        ->delete();

                    foreach ($uploadedFiles as $file) {
                        DB::table('tb_dokumen_kegiatan')->insert([
                            'laporan_kegiatan_id' => $id,
                            'diunggah_oleh' => $user->id,
                            'nama_file' => $file['nama_file'],
                            'path_file' => $file['file_id'],
                            'mime_type' => $file['mime_type'],
                            'ukuran_file' => $file['ukuran_file'],
                            'latitude' => $file['latitude'],
                            'longitude' => $file['longitude'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }

                if ($isTranslok) {
                    DB::table('tb_translok_alokasi')
                        ->where('id', $laporan->translok_alokasi_id)
                        ->update([
                            'status' => 'selesai',
                            'updated_at' => $now,
                        ]);
                } else {
                    DB::table('tb_penugasan')
                        ->where('id', $laporan->penugasan_id)
                        ->update([
                            'status' => 'selesai',
                            'updated_at' => $now,
                        ]);
                }

                if ($kegiatanId) {
                    $this->perbaruiStatusKegiatan((int) $kegiatanId);
                }
            });

            $laporanId = (int) $id;
            app()->terminating(function () use ($oldFilePaths, $laporanId) {
                if (!empty($oldFilePaths)) {
                    $this->hapusDokumenDrive($oldFilePaths);
                }
                try {
                    $this->notifyKetuaTimLaporan($laporanId, 'edit');
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Laporan kegiatan berhasil diperbarui.',
                'data' => $this->getDetailLaporan($id)
            ]);

        } catch (ValidationException $e) {
            $this->hapusDokumenDrive(array_column($uploadedFiles, 'file_id'));

            $firstError = collect($e->errors())->flatten()->first()
                ?? 'Validasi laporan kegiatan gagal.';

            return response()->json([
                'success' => false,
                'message' => $firstError,
                'errors' => $e->errors()
            ], 422);

        } catch (AuthorizationException $e) {
            $this->hapusDokumenDrive(array_column($uploadedFiles, 'file_id'));

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 403);

        } catch (Throwable $e) {
            $this->hapusDokumenDrive(array_column($uploadedFiles, 'file_id'));

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memperbarui laporan kegiatan.'
            ], 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        $user = $request->user();

        if ($user->role !== 'pegawai') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pegawai yang dapat menghapus laporan kegiatan.'
            ], 403);
        }

        $filePaths = [];
        $infoNotifikasi = null;

        try {
            DB::transaction(function () use (
                $user,
                $id,
                &$filePaths,
                &$infoNotifikasi
            ) {
                $laporan = DB::table('tb_laporan_kegiatan')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$laporan) {
                    throw ValidationException::withMessages([
                        'laporan' => ['Laporan kegiatan tidak ditemukan.']
                    ]);
                }

                $isTranslok = !empty($laporan->translok_alokasi_id);
                $kegiatanId = null;

                if ($isTranslok) {
                    $alokasi = DB::table('tb_translok_alokasi')
                        ->where('id', $laporan->translok_alokasi_id)
                        ->lockForUpdate()
                        ->first();

                    if (!$alokasi) {
                        throw ValidationException::withMessages([
                            'laporan' => ['Data alokasi translok tidak ditemukan.']
                        ]);
                    }

                    if (
                        (int) $alokasi->pegawai_id !== (int) $user->id ||
                        (int) $laporan->dilaporkan_oleh !== (int) $user->id
                    ) {
                        throw new AuthorizationException(
                            'Anda hanya dapat menghapus laporan milik sendiri.'
                        );
                    }

                    $kegiatanId = $alokasi->kegiatan_id;
                    $statusSebelumnya = !empty($alokasi->disetujui_pada) ? 'disetujui' : 'draft';
                } else {
                    $penugasan = DB::table('tb_penugasan')
                        ->where('id', $laporan->penugasan_id)
                        ->lockForUpdate()
                        ->first();

                    if (!$penugasan) {
                        throw ValidationException::withMessages([
                            'laporan' => ['Penugasan tidak ditemukan.']
                        ]);
                    }

                    if (
                        (int) $penugasan->ditugaskan_kepada !== (int) $user->id ||
                        (int) $laporan->dilaporkan_oleh !== (int) $user->id
                    ) {
                        throw new AuthorizationException(
                            'Anda hanya dapat menghapus laporan milik sendiri.'
                        );
                    }

                    $kegiatanId = $penugasan->kegiatan_id;
                }

                $infoNotifikasi = $this->getInfoNotifikasiLaporan((int) $id);

                $dokumen = DB::table('tb_dokumen_kegiatan')
                    ->where('laporan_kegiatan_id', $id)
                    ->get();

                foreach ($dokumen as $item) {
                    $filePaths[] = $item->path_file;
                }

                DB::table('tb_laporan_kegiatan')
                    ->where('id', $id)
                    ->delete();

                if ($isTranslok) {
                    DB::table('tb_translok_alokasi')
                        ->where('id', $laporan->translok_alokasi_id)
                        ->update([
                            'status' => $statusSebelumnya,
                            'updated_at' => now(),
                        ]);
                } else {
                    DB::table('tb_penugasan')
                        ->where('id', $laporan->penugasan_id)
                        ->update([
                            'status' => 'proses',
                            'updated_at' => now(),
                        ]);
                }

                if ($kegiatanId) {
                    DB::table('tb_kegiatan')
                        ->where('id', $kegiatanId)
                        ->update([
                            'status' => 'proses',
                            'updated_at' => now(),
                        ]);
                }
            });

            app()->terminating(function () use ($filePaths, $infoNotifikasi) {
                if (!empty($filePaths)) {
                    $this->hapusDokumenDrive($filePaths);
                }
                if ($infoNotifikasi) {
                    try {
                        $this->kirimPesanNotifikasiLaporan($infoNotifikasi, 'hapus');
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Laporan kegiatan berhasil dihapus. Status penugasan dan kegiatan dikembalikan.'
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Laporan kegiatan tidak ditemukan.',
                'errors' => $e->errors()
            ], 404);

        } catch (AuthorizationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 403);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat menghapus laporan kegiatan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * HELPER NOTIFIKASI WHATSAPP KE KETUA TIM
     * ======================================================
     */
    private function getInfoNotifikasiLaporan(int $laporanId)
    {
        return DB::table('tb_laporan_kegiatan as l')
            ->leftJoin('tb_penugasan as p', 'p.id', '=', 'l.penugasan_id')
            ->leftJoin('tb_translok_alokasi as ta', 'ta.id', '=', 'l.translok_alokasi_id')
            ->join('tb_kegiatan as k', function ($join) {
                $join->on('k.id', '=', DB::raw('COALESCE(p.kegiatan_id, ta.kegiatan_id)'));
            })
            ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
            ->join('users as ketua', 'ketua.id', '=', 't.ketua_id')
            ->join('users as pelapor', 'pelapor.id', '=', 'l.dilaporkan_oleh')
            ->where('l.id', $laporanId)
            ->select(
                'l.catatan',
                'l.tanggal_laporan',
                'k.nama_kegiatan',
                DB::raw('COALESCE(ta.catatan, k.lokasi) as lokasi'),
                't.nama_tim',
                'ketua.name as nama_ketua',
                'ketua.no_hp as no_hp_ketua',
                'pelapor.name as nama_pelapor'
            )
            ->first();
    }

    private function notifyKetuaTimLaporan(int $laporanId, string $aksi): void
    {
        $info = $this->getInfoNotifikasiLaporan($laporanId);

        if ($info) {
            $this->kirimPesanNotifikasiLaporan($info, $aksi);
        }
    }

    private function kirimPesanNotifikasiLaporan($info, string $aksi): void
    {
        if (empty($info->no_hp_ketua)) {
            return;
        }

        if ($aksi === 'tambah') {
            $pesan = "*PEMBERITAHUAN LAPORAN KEGIATAN BARU*\n\n"
                . "Halo *{$info->nama_ketua}* (Ketua {$info->nama_tim}),\n"
                . "Pegawai *{$info->nama_pelapor}* telah mengirimkan laporan hasil kegiatan:\n\n"
                . "• *Kegiatan:* {$info->nama_kegiatan}\n"
                . "• *Lokasi:* {$info->lokasi}\n"
                . "• *Catatan Laporan:* {$info->catatan}\n"
                . "• *Status Penugasan:* Selesai\n\n"
                . "Silakan buka aplikasi untuk meninjau laporan dan dokumentasi foto.";

        } elseif ($aksi === 'edit') {
            $pesan = "*PEMBERITAHUAN PERUBAHAN LAPORAN KEGIATAN*\n\n"
                . "Halo *{$info->nama_ketua}* (Ketua {$info->nama_tim}),\n"
                . "Pegawai *{$info->nama_pelapor}* telah memperbarui isi laporan hasil kegiatan:\n\n"
                . "• *Kegiatan:* {$info->nama_kegiatan}\n"
                . "• *Lokasi:* {$info->lokasi}\n"
                . "• *Catatan Terbaru:* {$info->catatan}\n\n"
                . "Silakan buka aplikasi untuk melihat pembaruan laporan.";

        } elseif ($aksi === 'hapus') {
            $pesan = "*PEMBERITAHUAN PENGHAPUSAN LAPORAN KEGIATAN*\n\n"
                . "Halo *{$info->nama_ketua}* (Ketua {$info->nama_tim}),\n"
                . "Pegawai *{$info->nama_pelapor}* telah menghapus laporan kegiatan berikut:\n\n"
                . "• *Kegiatan:* {$info->nama_kegiatan}\n"
                . "• *Lokasi:* {$info->lokasi}\n"
                . "• *Status Penugasan:* Kembali menjadi Proses\n\n"
                . "Pegawai terkait dapat menginput ulang laporan pada aplikasi.";
        } else {
            return;
        }

        $this->sendWhatsApp($info->no_hp_ketua, $pesan);
    }

    private function sendWhatsApp(string $target, string $message): void
    {
        try {
            $token = env('FONNTE_API_KEY');
            $url   = env('FONNTE_API_URL', 'https://api.fonnte.com/send');

            if (empty($token) || empty($url)) {
                return;
            }

            $nomor = preg_replace('/[^0-9]/', '', $target);
            if (str_starts_with($nomor, '0')) {
                $nomor = '62' . substr($nomor, 1);
            }

            Http::withHeaders([
                'Authorization' => $token,
            ])->timeout(10)->post($url, [
                'target'  => $nomor,
                'message' => $message,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Mengunggah dokumen ke Google Drive di luar transaksi database.
     */
    private function uploadDokumenKeDrive(array $dokumen): array
    {
        $googleDrive = app(GoogleDriveService::class);
        $uploaded = [];

        try {
            foreach ($dokumen as $item) {
                $foto = $item['foto'];
                $fileId = $googleDrive->upload($foto);

                if (!$fileId) {
                    throw new \RuntimeException(
                        'Gagal menyimpan foto dokumentasi ke Google Drive.'
                    );
                }

                $uploaded[] = [
                    'file_id' => $fileId,
                    'nama_file' => $foto->getClientOriginalName(),
                    'mime_type' => $foto->getMimeType(),
                    'ukuran_file' => $foto->getSize(),
                    'latitude' => $item['latitude'],
                    'longitude' => $item['longitude'],
                ];
            }
        } catch (Throwable $e) {
            $this->hapusDokumenDrive(array_column($uploaded, 'file_id'));
            throw $e;
        }

        return $uploaded;
    }

    private function hapusDokumenDrive(array $fileIds): void
    {
        if (empty($fileIds)) {
            return;
        }

        try {
            $googleDrive = app(GoogleDriveService::class);

            foreach (array_unique($fileIds) as $fileId) {
                if (empty($fileId)) {
                    continue;
                }

                try {
                    $googleDrive->delete($fileId);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function previewDokumen(Request $request, $id)
    {
        $user = $request->user();

        $query = DB::table('tb_dokumen_kegiatan as d')
            ->join('tb_laporan_kegiatan as l', 'l.id', '=', 'd.laporan_kegiatan_id')
            ->leftJoin('tb_penugasan as p', 'p.id', '=', 'l.penugasan_id')
            ->leftJoin('tb_translok_alokasi as ta', 'ta.id', '=', 'l.translok_alokasi_id')
            ->join('tb_kegiatan as k', function ($join) {
                $join->on('k.id', '=', DB::raw('COALESCE(p.kegiatan_id, ta.kegiatan_id)'));
            })
            ->where('d.id', $id)
            ->select(
                'd.id',
                'd.nama_file',
                'd.path_file',
                'd.mime_type'
            );

        $this->terapkanHakAkses($query, $user);

        $dokumen = $query->first();

        if (!$dokumen) {
            return response()->json([
                'success' => false,
                'message' => 'Dokumen tidak ditemukan.'
            ], 404);
        }

        try {
            $googleDrive = app(GoogleDriveService::class);

            $file = $googleDrive->download($dokumen->path_file);

            $namaFile = str_replace(
                ["\r", "\n", '"'],
                '',
                $dokumen->nama_file
            );

            return response()->stream(
                function () use ($file) {
                    echo $file->getBody()->getContents();
                },
                200,
                [
                    'Content-Type' => $dokumen->mime_type
                        ?: 'application/octet-stream',
                    'Content-Disposition' => 'inline; filename="' .
                        $namaFile . '"',
                    'Cache-Control' => 'private, no-store',
                ]
            );

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil gambar dari Google Drive.'
            ], 500);
        }
    }

    private function perbaruiStatusKegiatan(int $kegiatanId): void
    {
        $masihAdaPenugasan = DB::table('tb_penugasan')
            ->where('kegiatan_id', $kegiatanId)
            ->where('status', '!=', 'selesai')
            ->exists();

        $masihAdaTranslok = DB::table('tb_translok_alokasi')
            ->where('kegiatan_id', $kegiatanId)
            ->whereIn('status', ['draft', 'disetujui'])
            ->exists();

        DB::table('tb_kegiatan')
            ->where('id', $kegiatanId)
            ->update([
                'status' => ($masihAdaPenugasan || $masihAdaTranslok) ? 'proses' : 'selesai',
                'updated_at' => now(),
            ]);
    }

    private function getDokumen(int $laporanId)
    {
        return DB::table('tb_dokumen_kegiatan')
            ->where('laporan_kegiatan_id', $laporanId)
            ->select(
                'id',
                'laporan_kegiatan_id',
                'diunggah_oleh',
                'nama_file',
                'mime_type',
                'ukuran_file',
                'latitude',
                'longitude',
                'created_at'
            )
            ->orderBy('id')
            ->get()
            ->map(function ($item) {
                $item->preview_url = request()->getSchemeAndHttpHost()
                    . '/api/laporan-kegiatan/dokumen/' . $item->id . '/preview';

                return $item;
            });
    }

    private function getDetailLaporan(int $id)
    {
        $laporan = DB::table('tb_laporan_kegiatan as l')
            ->leftJoin('tb_penugasan as p', 'p.id', '=', 'l.penugasan_id')
            ->leftJoin('tb_translok_alokasi as ta', 'ta.id', '=', 'l.translok_alokasi_id')
            ->join('tb_kegiatan as k', function ($join) {
                $join->on('k.id', '=', DB::raw('COALESCE(p.kegiatan_id, ta.kegiatan_id)'));
            })
            ->join('users as u', 'u.id', '=', 'l.dilaporkan_oleh')
            ->where('l.id', $id)
            ->select(
                'l.*',
                DB::raw("IF(l.translok_alokasi_id IS NOT NULL, 'translok', 'reguler') as jenis_penugasan"),
                DB::raw('COALESCE(p.ditugaskan_kepada, ta.pegawai_id) as ditugaskan_kepada'),
                DB::raw('COALESCE(p.ditugaskan_oleh, ta.dialokasikan_oleh) as ditugaskan_oleh'),
                DB::raw('COALESCE(p.status, ta.status) as status_penugasan'),
                'k.id as kegiatan_id',
                'k.nama_kegiatan',
                'k.uraian_kegiatan',
                DB::raw('COALESCE(ta.catatan, k.lokasi) as lokasi'),
                DB::raw('COALESCE(ta.tanggal_mulai, k.tanggal_mulai) as tanggal_mulai'),
                DB::raw('COALESCE(ta.tanggal_selesai, k.tanggal_selesai) as tanggal_selesai'),
                'k.volume_jam',
                'ta.volume as volume_translok',
                'k.status as status_kegiatan',
                'u.name as nama_pelapor'
            )
            ->first();

        if ($laporan) {
            $laporan->dokumen = $this->getDokumen($id);
        }

        return $laporan;
    }

    private function terapkanHakAkses($query, $user): void
    {
        if ($user->role === 'pegawai') {
            $query->where(function ($q) use ($user) {
                $q->where('p.ditugaskan_kepada', $user->id)
                    ->orWhere('ta.pegawai_id', $user->id);
            });

        } elseif ($user->role === 'ketua_tim') {
            $query->whereExists(function ($subquery) use ($user) {
                $subquery->select(DB::raw(1))
                    ->from('tb_tim as t')
                    ->whereColumn('t.id', 'k.tim_id')
                    ->where('t.ketua_id', $user->id);
            });

        } elseif (!in_array($user->role, [
            'super_admin',
            'pimpinan',
            'operator'
        ])) {
            abort(403, 'Anda tidak memiliki akses untuk melihat laporan kegiatan.');
        }
    }
}