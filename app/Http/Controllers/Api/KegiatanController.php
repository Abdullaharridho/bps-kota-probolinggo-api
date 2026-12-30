<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidatorInstance;
use Throwable;

class KegiatanController extends Controller
{
    private const STATUS_DINAS = [
        'dalam_dinas',
        'luar_dinas',
        'non_dinas'
    ];

    /**
     * ======================================================
     * HELPER DETEKSI NAMA KOLOM & JOIN BERANTAI
     * tb_kegiatan -> tb_iki -> tb_rk_anggota -> tb_proyek -> tb_rk_ketua
     * ======================================================
     */
    private function resolveColumn(string $table, array $candidates, ?string $default = null): ?string
    {
        if (!Schema::hasTable($table)) {
            return $default;
        }

        $columns = Schema::getColumnListing($table);
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $columns, true)) {
                return $candidate;
            }
        }

        return $default;
    }

    /**
     * ======================================================
     * HELPER CARI SEMUA ID_IKI OTOMATIS DARI ID_RK_KETUA
     * tb_iki -> tb_proyek -> tb_rk_ketua
     * ======================================================
     */
    private function resolveIdIkisFromRkKetua($idRkKetua): array
    {
        if (empty($idRkKetua)) {
            return [];
        }

        return DB::table('tb_iki')
            ->join('tb_proyek', 'tb_iki.id_proyek', '=', 'tb_proyek.id_proyek')
            ->where('tb_proyek.id_rk_ketua', $idRkKetua)
            ->pluck('tb_iki.id')
            ->map(fn ($id) => (int) $id)
            ->toArray();
    }

    /**
     * ======================================================
     * HELPER SINKRONISASI STATUS TB_IKI
     * - Tidak ada kegiatan -> 'draft'
     * - Masih ada kegiatan belum selesai -> 'proses'
     * - Semua kegiatan sudah selesai -> 'selesai'
     * ======================================================
     */
    private function perbaruiStatusIki(?int $idIki): void
    {
        if (empty($idIki)) {
            return;
        }

        $totalKegiatan = DB::table('tb_kegiatan')
            ->where('id_iki', $idIki)
            ->count();

        if ($totalKegiatan === 0) {
            $statusBaru = 'draft';
        } else {
            $masihAdaBelumSelesai = DB::table('tb_kegiatan')
                ->where('id_iki', $idIki)
                ->where('status', '!=', 'selesai')
                ->exists();

            $statusBaru = $masihAdaBelumSelesai ? 'proses' : 'selesai';
        }

        DB::table('tb_iki')
            ->where('id', $idIki)
            ->update([
                'status' => $statusBaru,
            ]);
    }

    private function applyIkiChainJoins($query): array
    {
        $query->leftJoin('tb_iki', 'tb_kegiatan.id_iki', '=', 'tb_iki.id');

        $hasRkAnggota = Schema::hasTable('tb_rk_anggota');
        $hasProyek = Schema::hasTable('tb_proyek');
        $hasRkKetua = Schema::hasTable('tb_rk_ketua');

        $fkRkAnggota = $this->resolveColumn('tb_iki', ['id_rk_anggota', 'rk_anggota_id']);
        $pkRkAnggota = $this->resolveColumn('tb_rk_anggota', ['id_rk_anggota', 'id'], 'id');

        $fkProyek = $this->resolveColumn('tb_rk_anggota', ['id_proyek', 'proyek_id']);
        $pkProyek = $this->resolveColumn('tb_proyek', ['id_proyek', 'id'], 'id');

        $fkRkKetua = $this->resolveColumn('tb_proyek', ['id_rk_ketua', 'rk_ketua_id']);
        $pkRkKetua = 'id_rk_ketua';

        if ($hasRkAnggota && $fkRkAnggota) {
            $query->leftJoin('tb_rk_anggota', "tb_iki.{$fkRkAnggota}", '=', "tb_rk_anggota.{$pkRkAnggota}");
        }

        if ($hasProyek && $hasRkAnggota && $fkRkAnggota && $fkProyek) {
            $query->leftJoin('tb_proyek', "tb_rk_anggota.{$fkProyek}", '=', "tb_proyek.{$pkProyek}");
        }

        if ($hasRkKetua && $hasProyek && $fkProyek && $fkRkKetua) {
            $query->leftJoin('tb_rk_ketua', "tb_proyek.{$fkRkKetua}", '=', "tb_rk_ketua.{$pkRkKetua}");
        }

        $joinedRkKetua = ($hasRkKetua && $hasProyek && $fkProyek && $fkRkKetua);
        $joinedProyek = ($hasProyek && $hasRkAnggota && $fkRkAnggota && $fkProyek);
        $joinedRkAnggota = ($hasRkAnggota && $fkRkAnggota);

        return [
            'joined_rk_ketua' => $joinedRkKetua,
            'selects' => [
                $joinedRkKetua ? 'tb_rk_ketua.id_rk_ketua' : DB::raw('NULL as id_rk_ketua'),
                $joinedRkKetua ? 'tb_rk_ketua.kd_rk_ketua' : DB::raw('NULL as kd_rk_ketua'),
                $joinedRkKetua ? 'tb_rk_ketua.rk_ketua' : DB::raw('NULL as rk_ketua'),
                $joinedProyek ? "tb_proyek.{$pkProyek} as id_proyek" : DB::raw('NULL as id_proyek'),
                ($joinedProyek && ($col = $this->resolveColumn('tb_proyek', ['nama_proyek', 'proyek', 'nama'])))
                    ? "tb_proyek.{$col} as nama_proyek"
                    : DB::raw('NULL as nama_proyek'),
                $joinedRkAnggota ? "tb_rk_anggota.{$pkRkAnggota} as id_rk_anggota" : DB::raw('NULL as id_rk_anggota'),
                ($joinedRkAnggota && ($col = $this->resolveColumn('tb_rk_anggota', ['nama_rk_anggota', 'rk_anggota', 'rencana_kinerja', 'nama'])))
                    ? "tb_rk_anggota.{$col} as rk_anggota"
                    : DB::raw('NULL as rk_anggota'),
            ],
        ];
    }

    /**
     * ======================================================
     * DROPDOWN RK KETUA (BERDASARKAN TIM / KETUA & TAHUN)
     * ======================================================
     */
    public function getRkKetua(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user || !in_array($user->role, ['super_admin', 'operator', 'ketua_tim', 'pimpinan'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk melihat RK Ketua.'
                ], 403);
            }

            $query = DB::table('tb_rk_ketua')
                ->select(
                    'id_rk_ketua',
                    'id_iku',
                    'kd_rk_ketua',
                    'rk_ketua',
                    'tim_id',
                    'ketua_id',
                    'tahun'
                );

            // Jika ketua_tim, tampilkan RK Ketua milik timnya / dirinya sendiri
            if ($user->role === 'ketua_tim') {
                $timId = $this->getTimKetua($user->id);

                $query->where(function ($q) use ($user, $timId) {
                    $q->where('ketua_id', $user->id);
                    if ($timId) {
                        $q->orWhere('tim_id', $timId);
                    }
                });
            }

            // Jika operator/admin mengirim parameter tim_id
            if ($request->filled('tim_id')) {
                $query->where('tim_id', $request->tim_id);
            }

            // Filter tahun (default tahun berjalan jika tidak dikirim)
            $tahun = $request->filled('tahun') ? $request->tahun : date('Y');
            $query->where('tahun', $tahun);

            // Pencarian opsional
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('rk_ketua', 'like', "%{$search}%")
                      ->orWhere('kd_rk_ketua', 'like', "%{$search}%");
                });
            }

            $data = $query
                ->orderBy('kd_rk_ketua', 'asc')
                ->get();

            return response()->json([
                'success' => true,
                'message' => 'Daftar RK Ketua berhasil diambil.',
                'data' => $data
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil data RK Ketua.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * DAFTAR KEGIATAN
     * ======================================================
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user || !in_array($user->role, ['super_admin', 'operator', 'ketua_tim', 'pimpinan', 'pegawai'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk melihat kegiatan.'
                ], 403);
            }

            $query = DB::table('tb_kegiatan');
            $chain = $this->applyIkiChainJoins($query);

            $query->select(array_merge([
                'tb_kegiatan.id',
                'tb_kegiatan.tim_id',
                'tb_kegiatan.id_iki',
                'tb_iki.tahun as tahun_iki',
                'tb_iki.rencana_kinerja',
                'tb_iki.iki',
                'tb_kegiatan.nama_kegiatan',
                'tb_kegiatan.uraian_kegiatan',
                'tb_kegiatan.lokasi',
                'tb_kegiatan.tanggal_mulai',
                'tb_kegiatan.tanggal_selesai',
                'tb_kegiatan.volume_jam',
                'tb_kegiatan.jam_mulai',
                'tb_kegiatan.jam_selesai',
                'tb_kegiatan.status',
                'tb_kegiatan.status_dinas',
                'tb_kegiatan.created_at',
                'tb_kegiatan.updated_at'
            ], $chain['selects']));

            // Ketua tim hanya melihat kegiatan tim sendiri.
            if ($user->role === 'ketua_tim') {
                $timId = $this->getTimKetua($user->id);

                if (!$timId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda belum terdaftar sebagai ketua tim.'
                    ], 403);
                }

                $query->where('tb_kegiatan.tim_id', $timId);
            }

            // Pegawai melihat kegiatan yang ditugaskan kepadanya.
            if ($user->role === 'pegawai') {
                $query->whereIn('tb_kegiatan.id', function ($sub) use ($user) {
                    $sub->select('kegiatan_id')
                        ->from('tb_penugasan')
                        ->where('ditugaskan_kepada', $user->id);
                });
            }

            // Pencarian kegiatan.
            if ($request->filled('search')) {
                $search = $request->search;

                $query->where(function ($q) use ($search, $chain) {
                    $q->where('tb_kegiatan.nama_kegiatan', 'like', "%{$search}%")
                        ->orWhere('tb_kegiatan.uraian_kegiatan', 'like', "%{$search}%")
                        ->orWhere('tb_kegiatan.lokasi', 'like', "%{$search}%")
                        ->orWhere('tb_iki.iki', 'like', "%{$search}%");

                    if ($chain['joined_rk_ketua']) {
                        $q->orWhere('tb_rk_ketua.rk_ketua', 'like', "%{$search}%");
                    }
                });
            }

            // Filter status.
            if ($request->filled('status')) {
                $query->where('tb_kegiatan.status', $request->status);
            }

            // Filter status dinas.
            if ($request->filled('status_dinas')) {
                $query->where('tb_kegiatan.status_dinas', $request->status_dinas);
            }

            // Filter IKI.
            if ($request->filled('id_iki')) {
                $query->where('tb_kegiatan.id_iki', $request->id_iki);
            }

            // Filter RK Ketua.
            if ($request->filled('id_rk_ketua') && $chain['joined_rk_ketua']) {
                $query->where('tb_rk_ketua.id_rk_ketua', $request->id_rk_ketua);
            }

            // Filter Tahun IKI.
            if ($request->filled('tahun')) {
                $query->where('tb_iki.tahun', $request->tahun);
            }

            $data = $query
                ->orderBy('tb_kegiatan.tanggal_mulai', 'desc')
                ->orderBy('tb_kegiatan.created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'message' => 'Daftar kegiatan berhasil diambil.',
                'data' => $data
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil data kegiatan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * DETAIL KEGIATAN
     * ======================================================
     */
    public function show(Request $request, $id)
    {
        try {
            $user = $request->user();

            if (!$user || !in_array($user->role, ['super_admin', 'operator', 'ketua_tim', 'pimpinan', 'pegawai'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk melihat detail kegiatan.'
                ], 403);
            }

            $query = DB::table('tb_kegiatan');
            $chain = $this->applyIkiChainJoins($query);

            $query->select(array_merge([
                'tb_kegiatan.*',
                'tb_iki.tahun as tahun_iki',
                'tb_iki.rencana_kinerja',
                'tb_iki.iki'
            ], $chain['selects']))
            ->where('tb_kegiatan.id', $id);

            if ($user->role === 'ketua_tim') {
                $timId = $this->getTimKetua($user->id);

                if (!$timId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda belum terdaftar sebagai ketua tim.'
                    ], 403);
                }

                $query->where('tb_kegiatan.tim_id', $timId);
            }

            if ($user->role === 'pegawai') {
                $query->whereIn('tb_kegiatan.id', function ($sub) use ($user) {
                    $sub->select('kegiatan_id')
                        ->from('tb_penugasan')
                        ->where('ditugaskan_kepada', $user->id);
                });
            }

            $kegiatan = $query->first();

            if (!$kegiatan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data kegiatan tidak ditemukan.'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'Detail kegiatan berhasil diambil.',
                'data' => $kegiatan
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil detail kegiatan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * TAMBAH KEGIATAN
     * ======================================================
     */
    public function store(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user || !in_array($user->role, ['operator', 'ketua_tim'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk menambahkan kegiatan.'
                ], 403);
            }

            // Ketua tim otomatis menggunakan tim miliknya.
            if ($user->role === 'ketua_tim') {
                $timId = $this->getTimKetua($user->id);

                if (!$timId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda belum terdaftar sebagai ketua tim.'
                    ], 403);
                }

                // Abaikan tim_id yang dikirim dari aplikasi.
                $request->merge([
                    'tim_id' => $timId
                ]);
            }

            // Operator tetap wajib mengirim tim_id.
            $validator = $this->validateKegiatan($request);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data kegiatan tidak valid.',
                    'errors' => $validator->errors()
                ], 422);
            }

            $validated = $validator->validated();
            $now = now();

            // Tentukan daftar id_iki yang akan dibuatkan kegiatan
            $idIkiList = [];
            if (!empty($validated['id_iki'])) {
                $idIkiList = [(int) $validated['id_iki']];
            } elseif (!empty($validated['id_rk_ketua'])) {
                $idIkiList = $this->resolveIdIkisFromRkKetua($validated['id_rk_ketua']);
            }

            // Jika ternyata tidak ada IKI sama sekali, tetap insert 1 kegiatan dengan id_iki null
            if (empty($idIkiList)) {
                $idIkiList = [null];
            }

            $insertedIds = [];
            foreach ($idIkiList as $idIki) {
                $insertData = [
                    'tim_id' => $validated['tim_id'],
                    'id_iki' => $idIki,
                    'nama_kegiatan' => $validated['nama_kegiatan'],
                    'uraian_kegiatan' => $validated['uraian_kegiatan'] ?? null,
                    'lokasi' => $validated['lokasi'],
                    'tanggal_mulai' => $validated['tanggal_mulai'],
                    'tanggal_selesai' => $validated['tanggal_selesai'],
                    'volume_jam' => $validated['volume_jam'],
                    'jam_mulai' => $validated['jam_mulai'] ?? null,
                    'jam_selesai' => $validated['jam_selesai'] ?? null,
                    'status_dinas' => $validated['status_dinas'],
                    'status' => 'baru',
                    'created_at' => $now,
                    'updated_at' => $now
                ];

                if (Schema::hasColumn('tb_kegiatan', 'tahun')) {
                    $insertData['tahun'] = (int) date('Y', strtotime($validated['tanggal_mulai']));
                }

                $newId = DB::table('tb_kegiatan')->insertGetId($insertData);
                $insertedIds[] = $newId;

                // Perbarui status tb_iki menjadi 'proses' (atau sesuai kondisi kegiatan)
                if (!empty($idIki)) {
                    $this->perbaruiStatusIki((int) $idIki);
                }
            }

            // Ambil data kegiatan pertama sebagai response (tetap kompatibel dengan model Android)
            $kegiatanQuery = DB::table('tb_kegiatan');
            $chain = $this->applyIkiChainJoins($kegiatanQuery);
            $kegiatan = $kegiatanQuery
                ->select(array_merge([
                    'tb_kegiatan.*',
                    'tb_iki.tahun as tahun_iki',
                    'tb_iki.rencana_kinerja',
                    'tb_iki.iki'
                ], $chain['selects']))
                ->where('tb_kegiatan.id', $insertedIds[0])
                ->first();

            // Kirim notifikasi WhatsApp ke Ketua Tim jika input berasal dari Operator
            if ($user->role === 'operator' && $kegiatan) {
                $this->notifyTimKegiatanBaru($kegiatan);
            }

            return response()->json([
                'success' => true,
                'message' => count($insertedIds) > 1
                    ? count($insertedIds) . ' kegiatan berhasil ditambahkan untuk semua anggota RK Ketua.'
                    : 'Kegiatan berhasil ditambahkan.',
                'data' => $kegiatan
            ], 201);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat menambahkan kegiatan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * UPDATE KEGIATAN
     * ======================================================
     */
    public function update(Request $request, $id)
    {
        try {
            $user = $request->user();

            if (!$user || !in_array($user->role, ['operator', 'ketua_tim'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk mengubah kegiatan.'
                ], 403);
            }

            $query = DB::table('tb_kegiatan')
                ->where('id', $id);

            if ($user->role === 'ketua_tim') {
                $timIdKetua = $this->getTimKetua($user->id);

                if (!$timIdKetua) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda belum terdaftar sebagai ketua tim.'
                    ], 403);
                }

                $query->where('tim_id', $timIdKetua);
            }

            $kegiatan = $query->first();

            if (!$kegiatan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data kegiatan tidak ditemukan.'
                ], 404);
            }

            // Simpan ID tim lama dan ID IKI lama sebelum diubah
            $timIdLama = $kegiatan->tim_id;
            $idIkiLama = $kegiatan->id_iki;

            // Ketua tim selalu mempertahankan tim kegiatan sebelumnya.
            if ($user->role === 'ketua_tim') {
                $request->merge([
                    'tim_id' => $kegiatan->tim_id
                ]);
            }

            $validator = $this->validateKegiatan($request, true);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data kegiatan tidak valid.',
                    'errors' => $validator->errors()
                ], 422);
            }

            $validated = $validator->validated();

            $updateData = [
                'nama_kegiatan' => $validated['nama_kegiatan'],
                'uraian_kegiatan' => $validated['uraian_kegiatan'] ?? null,
                'lokasi' => $validated['lokasi'],
                'tanggal_mulai' => $validated['tanggal_mulai'],
                'tanggal_selesai' => $validated['tanggal_selesai'],
                'volume_jam' => $validated['volume_jam'],
                'jam_mulai' => $validated['jam_mulai'] ?? null,
                'jam_selesai' => $validated['jam_selesai'] ?? null,
                'updated_at' => now()
            ];

            if (Schema::hasColumn('tb_kegiatan', 'tahun')) {
                $updateData['tahun'] = (int) date('Y', strtotime($validated['tanggal_mulai']));
            }

            // Status dinas hanya diubah jika dikirim.
            if (array_key_exists('status_dinas', $validated)) {
                $updateData['status_dinas'] = $validated['status_dinas'];
            }

            // IKI diubah jika id_iki dikirim, atau otomatis dicari dari id_rk_ketua jika dikirim.
            if (array_key_exists('id_iki', $validated) && !empty($validated['id_iki'])) {
                $updateData['id_iki'] = $validated['id_iki'];
            } elseif (array_key_exists('id_rk_ketua', $validated)) {
                $ikiList = $this->resolveIdIkisFromRkKetua($validated['id_rk_ketua']);
                $updateData['id_iki'] = $ikiList[0] ?? null;
            } elseif (array_key_exists('id_iki', $validated)) {
                $updateData['id_iki'] = $validated['id_iki'];
            }

            // Tim hanya dapat diganti oleh operator.
            if ($user->role === 'operator' && array_key_exists('tim_id', $validated)) {
                $updateData['tim_id'] = $validated['tim_id'];
            }

            DB::table('tb_kegiatan')
                ->where('id', $id)
                ->update($updateData);

            // Sinkronkan status IKI lama dan baru jika berubah
            $idIkiSekarang = array_key_exists('id_iki', $updateData) ? $updateData['id_iki'] : $idIkiLama;

            if (!empty($idIkiLama) && (int) $idIkiLama !== (int) $idIkiSekarang) {
                $this->perbaruiStatusIki((int) $idIkiLama);
            }
            if (!empty($idIkiSekarang)) {
                $this->perbaruiStatusIki((int) $idIkiSekarang);
            }

            $dataQuery = DB::table('tb_kegiatan');
            $chain = $this->applyIkiChainJoins($dataQuery);
            $data = $dataQuery
                ->select(array_merge([
                    'tb_kegiatan.*',
                    'tb_iki.tahun as tahun_iki',
                    'tb_iki.rencana_kinerja',
                    'tb_iki.iki'
                ], $chain['selects']))
                ->where('tb_kegiatan.id', $id)
                ->first();

            // Kirim notifikasi WhatsApp jika Operator mengubah tim kegiatan
            if ($user->role === 'operator' && isset($validated['tim_id']) && (int) $validated['tim_id'] !== (int) $timIdLama) {
                $this->notifyPengalihanTim($data, $timIdLama, $validated['tim_id']);
            }

            return response()->json([
                'success' => true,
                'message' => 'Data kegiatan berhasil diperbarui.',
                'data' => $data
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memperbarui kegiatan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * HAPUS KEGIATAN
     * ======================================================
     */
    public function destroy(Request $request, $id)
    {
        try {
            $user = $request->user();

            if (!$user || !in_array($user->role, ['operator', 'ketua_tim'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk menghapus kegiatan.'
                ], 403);
            }

            $query = DB::table('tb_kegiatan')
                ->where('id', $id);

            if ($user->role === 'ketua_tim') {
                $timId = $this->getTimKetua($user->id);

                if (!$timId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda belum terdaftar sebagai ketua tim.'
                    ], 403);
                }

                $query->where('tim_id', $timId);
            }

            $kegiatan = $query->first();

            if (!$kegiatan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data kegiatan tidak ditemukan.'
                ], 404);
            }

            // Periksa apakah kegiatan sudah memiliki penugasan.
            $memilikiPenugasan = DB::table('tb_penugasan')
                ->where('kegiatan_id', $id)
                ->exists();

            if ($memilikiPenugasan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Kegiatan tidak dapat dihapus karena sudah memiliki data penugasan.'
                ], 409);
            }

            $idIki = $kegiatan->id_iki;

            DB::table('tb_kegiatan')
                ->where('id', $id)
                ->delete();

            // Jika tidak ada lagi kegiatan pada IKI tersebut, status otomatis kembali ke 'draft'
            if (!empty($idIki)) {
                $this->perbaruiStatusIki((int) $idIki);
            }

            return response()->json([
                'success' => true,
                'message' => 'Kegiatan berhasil dihapus.'
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat menghapus kegiatan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * AMBIL ID TIM KETUA
     * ======================================================
     */
    private function getTimKetua($userId)
    {
        return DB::table('tb_tim')
            ->where('ketua_id', $userId)
            ->value('id');
    }

    /**
     * ======================================================
     * HELPER NOTIFIKASI WHATSAPP
     * ======================================================
     */
    private function getDetailKetuaTim($timId)
    {
        return DB::table('tb_tim')
            ->join('users', 'tb_tim.ketua_id', '=', 'users.id')
            ->where('tb_tim.id', $timId)
            ->select(
                'tb_tim.nama_tim',
                'users.name as nama_ketua',
                'users.no_hp'
            )
            ->first();
    }

    private function notifyTimKegiatanBaru($kegiatan)
    {
        $tim = $this->getDetailKetuaTim($kegiatan->tim_id);

        if (!$tim || empty($tim->no_hp)) {
            return;
        }

        $pesan = "*PEMBERITAHUAN KEGIATAN BARU*\n\n"
            . "Halo *{$tim->nama_ketua}* (Ketua {$tim->nama_tim}),\n"
            . "Operator telah menambahkan kegiatan baru untuk tim Anda yang memerlukan penugasan pegawai:\n\n"
            . "• *Kegiatan:* {$kegiatan->nama_kegiatan}\n"
            . "• *Lokasi:* {$kegiatan->lokasi}\n"
            . "• *Tanggal:* {$kegiatan->tanggal_mulai} s/d {$kegiatan->tanggal_selesai}\n"
            . "• *Volume:* {$kegiatan->volume_jam} Jam\n\n"
            . "Silakan buka aplikasi untuk segera mengatur penugasan.";

        $this->sendWhatsApp($tim->no_hp, $pesan);
    }

    private function notifyPengalihanTim($kegiatan, $timIdLama, $timIdBaru)
    {
        $timLama = $this->getDetailKetuaTim($timIdLama);
        $timBaru = $this->getDetailKetuaTim($timIdBaru);

        $namaTimBaru = $timBaru ? $timBaru->nama_tim : 'Tim lain';

        if ($timLama && !empty($timLama->no_hp)) {
            $pesanTimLama = "*PEMBERITAHUAN PENGALIHAN KEGIATAN*\n\n"
                . "Halo *{$timLama->nama_ketua}* (Ketua {$timLama->nama_tim}),\n"
                . "Kegiatan berikut batal dilaksanakan oleh tim Anda dan telah dialihkan oleh Operator ke *{$namaTimBaru}*:\n\n"
                . "• *Kegiatan:* {$kegiatan->nama_kegiatan}\n"
                . "• *Lokasi:* {$kegiatan->lokasi}\n"
                . "• *Tanggal:* {$kegiatan->tanggal_mulai} s/d {$kegiatan->tanggal_selesai}\n\n"
                . "Terima kasih atas perhatiannya.";

            $this->sendWhatsApp($timLama->no_hp, $pesanTimLama);
        }

        if ($timBaru && !empty($timBaru->no_hp)) {
            $pesanTimBaru = "*PEMBERITAHUAN KEGIATAN DIALIHKAN*\n\n"
                . "Halo *{$timBaru->nama_ketua}* (Ketua {$timBaru->nama_tim}),\n"
                . "Operator telah mengalihkan kegiatan berikut kepada tim Anda dan memerlukan penugasan pegawai:\n\n"
                . "• *Kegiatan:* {$kegiatan->nama_kegiatan}\n"
                . "• *Lokasi:* {$kegiatan->lokasi}\n"
                . "• *Tanggal:* {$kegiatan->tanggal_mulai} s/d {$kegiatan->tanggal_selesai}\n"
                . "• *Volume:* {$kegiatan->volume_jam} Jam\n\n"
                . "Silakan buka aplikasi untuk segera mengatur penugasan.";

            $this->sendWhatsApp($timBaru->no_hp, $pesanTimBaru);
        }
    }

    private function sendWhatsApp(string $target, string $message)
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
     * ======================================================
     * VALIDASI DATA KEGIATAN
     * ======================================================
     */
    private function validateKegiatan(
        Request $request,
        bool $isUpdate = false
    ): ValidatorInstance {
        $validator = Validator::make(
            $request->all(),
            [
                'tim_id' => $isUpdate
                    ? [
                        'sometimes',
                        'required',
                        'integer',
                        'exists:tb_tim,id'
                    ]
                    : [
                        'required',
                        'integer',
                        'exists:tb_tim,id'
                    ],

                'id_iki' => [
                    'nullable',
                    'integer',
                    'exists:tb_iki,id'
                ],

                'id_rk_ketua' => [
                    'nullable',
                    'integer',
                    'exists:tb_rk_ketua,id_rk_ketua'
                ],

                'nama_kegiatan' => [
                    'required',
                    'string',
                    'max:255'
                ],

                'uraian_kegiatan' => [
                    'nullable',
                    'string'
                ],

                'lokasi' => [
                    'required',
                    'string'
                ],

                'tanggal_mulai' => [
                    'required',
                    'date'
                ],

                'tanggal_selesai' => [
                    'required',
                    'date',
                    'after_or_equal:tanggal_mulai'
                ],

                'status_dinas' => $isUpdate
                    ? [
                        'sometimes',
                        'required',
                        Rule::in(self::STATUS_DINAS)
                    ]
                    : [
                        'required',
                        Rule::in(self::STATUS_DINAS)
                    ],

                'volume_jam' => [
                    'required',
                    'numeric',
                    'min:0.01',
                    'max:999.99'
                ],

                'jam_mulai' => [
                    'nullable',
                    'date_format:H:i'
                ],

                'jam_selesai' => [
                    'nullable',
                    'date_format:H:i',
                    'after:jam_mulai'
                ]
            ],
            [
                'tim_id.required' => 'Tim wajib dipilih.',
                'tim_id.integer' => 'Tim tidak valid.',
                'tim_id.exists' => 'Tim yang dipilih tidak ditemukan.',

                'id_iki.integer' => 'IKI tidak valid.',
                'id_iki.exists' => 'IKI yang dipilih tidak ditemukan.',

                'id_rk_ketua.integer' => 'RK Ketua tidak valid.',
                'id_rk_ketua.exists' => 'RK Ketua yang dipilih tidak ditemukan.',

                'nama_kegiatan.required' => 'Nama kegiatan wajib diisi.',
                'nama_kegiatan.string' => 'Nama kegiatan harus berupa teks.',
                'nama_kegiatan.max' => 'Nama kegiatan maksimal 255 karakter.',

                'uraian_kegiatan.string' => 'Uraian kegiatan harus berupa teks.',

                'lokasi.required' => 'Lokasi kegiatan wajib diisi.',
                'lokasi.string' => 'Lokasi kegiatan harus berupa teks.',

                'tanggal_mulai.required' => 'Tanggal mulai wajib diisi.',
                'tanggal_mulai.date' => 'Tanggal mulai tidak valid.',

                'tanggal_selesai.required' => 'Tanggal selesai wajib diisi.',
                'tanggal_selesai.date' => 'Tanggal selesai tidak valid.',
                'tanggal_selesai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',

                'status_dinas.required' => 'Status dinas wajib dipilih.',
                'status_dinas.in' => 'Status dinas harus dalam_dinas, luar_dinas, atau non_dinas.',

                'volume_jam.required' => 'Volume jam wajib diisi.',
                'volume_jam.numeric' => 'Volume jam harus berupa angka.',
                'volume_jam.min' => 'Volume jam minimal 0,01 jam.',
                'volume_jam.max' => 'Volume jam maksimal 999,99 jam.',

                'jam_mulai.date_format' => 'Format jam mulai harus HH:MM.',
                'jam_selesai.date_format' => 'Format jam selesai harus HH:MM.',
                'jam_selesai.after' => 'Jam selesai harus setelah jam mulai.'
            ]
        );

        $validator->after(function (ValidatorInstance $validator) {
            $data = $validator->getData();

            if (
                !isset($data['volume_jam']) ||
                !is_numeric($data['volume_jam'])
            ) {
                return;
            }

            $volumeJam = (float) $data['volume_jam'];

            if ($volumeJam < 8) {
                if (empty($data['jam_mulai'])) {
                    $validator->errors()->add(
                        'jam_mulai',
                        'Jam mulai wajib diisi jika volume kegiatan kurang dari 8 jam.'
                    );
                }

                if (empty($data['jam_selesai'])) {
                    $validator->errors()->add(
                        'jam_selesai',
                        'Jam selesai wajib diisi jika volume kegiatan kurang dari 8 jam.'
                    );
                }
            }
        });

        return $validator;
    }
}