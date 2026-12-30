<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

class PenugasanController extends Controller
{
    /**
     * ======================================================
     * HELPER DETEKSI NAMA KOLOM TABEL TRANSLOK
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
     * HELPER JOIN BERANTAI tb_iki -> tb_rk_anggota -> tb_proyek -> tb_rk_ketua
     * untuk mendapatkan id_rk_ketua, id_iku, dan rk_ketua.
     * ======================================================
     */
    private function applyIkiToRkKetuaJoins($query, string $ikiAlias = 'iki'): array
    {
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
            $query->leftJoin('tb_rk_anggota as rka', "{$ikiAlias}.{$fkRkAnggota}", '=', "rka.{$pkRkAnggota}");
        }

        if ($hasProyek && $hasRkAnggota && $fkRkAnggota && $fkProyek) {
            $query->leftJoin('tb_proyek as pr', "rka.{$fkProyek}", '=', "pr.{$pkProyek}");
        }

        $joinedRkKetua = ($hasRkKetua && $hasProyek && $fkProyek && $fkRkKetua);
        if ($joinedRkKetua) {
            $query->leftJoin('tb_rk_ketua as rkk', "pr.{$fkRkKetua}", '=', "rkk.{$pkRkKetua}");
        }

        return [
            'joined_rk_ketua' => $joinedRkKetua,
            'selects' => [
                $joinedRkKetua ? 'rkk.id_rk_ketua' : DB::raw('NULL as id_rk_ketua'),
                $joinedRkKetua ? 'rkk.id_iku' : DB::raw('NULL as id_iku'),
                $joinedRkKetua ? 'rkk.rk_ketua' : DB::raw('NULL as rk_ketua'),
            ],
        ];
    }

    /**
     * ======================================================
     * AMBIL ID IKU DARI RK KETUA (OPSIONAL FILTER USER ID)
     * ======================================================
     */
    public function getIkuByRkKetua(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'id_rk_ketua' => ['required', 'integer', 'exists:tb_rk_ketua,id_rk_ketua'],
                'user_id' => ['nullable', 'integer', 'exists:users,id'],
            ], [
                'id_rk_ketua.required' => 'RK Ketua wajib dipilih.',
                'id_rk_ketua.exists' => 'Data RK Ketua tidak ditemukan.',
                'user_id.exists' => 'Data pegawai tidak ditemukan.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Parameter tidak valid.',
                    'errors' => $validator->errors()
                ], 422);
            }

            $rkKetua = DB::table('tb_rk_ketua')
                ->where('id_rk_ketua', $request->id_rk_ketua)
                ->select(
                    'id_rk_ketua',
                    'id_iku',
                    'kd_rk_ketua',
                    'rk_ketua',
                    'tim_id',
                    'ketua_id',
                    'tahun'
                )
                ->first();

            return response()->json([
                'success' => true,
                'message' => 'Data IKU dari RK Ketua berhasil diambil.',
                'data' => $rkKetua
            ], 200);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil data IKU.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * HELPER AMBIL DAFTAR ID PEGAWAI YANG TERELASI DENGAN IKI/RK
     * Mengambil SEMUA user_id yang berada di id_rk_ketua / id_proyek yang sama
     * ======================================================
     */
    private function getAllowedPegawaiIdsByIki($idIki): ?array
    {
        if (empty($idIki) || !Schema::hasTable('tb_iki')) {
            return null;
        }

        $iki = DB::table('tb_iki')->where('id', $idIki)->first();
        if (!$iki) {
            return null;
        }

        $userCol = $this->resolveColumn('tb_iki', [
            'user_id',
            'pegawai_id',
            'id_user',
            'id_pegawai',
        ]);

        // 1. Cari id_rk_ketua dari tb_iki -> tb_proyek -> tb_rk_ketua
        if ($userCol && Schema::hasTable('tb_proyek') && !empty($iki->id_proyek)) {
            $idRkKetua = DB::table('tb_proyek')
                ->where('id_proyek', $iki->id_proyek)
                ->value('id_rk_ketua');

            if (!empty($idRkKetua)) {
                $ids = DB::table('tb_iki as i')
                    ->join('tb_proyek as p', 'p.id_proyek', '=', 'i.id_proyek')
                    ->where('p.id_rk_ketua', $idRkKetua)
                    ->whereNotNull("i.{$userCol}")
                    ->pluck("i.{$userCol}")
                    ->map(fn ($v) => (int) $v)
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($ids)) {
                    return $ids;
                }
            }

            // Fallback: ambil semua user_id di id_proyek yang sama
            $idsProyek = DB::table('tb_iki')
                ->where('id_proyek', $iki->id_proyek)
                ->whereNotNull($userCol)
                ->pluck($userCol)
                ->map(fn ($v) => (int) $v)
                ->unique()
                ->values()
                ->all();

            if (!empty($idsProyek)) {
                return $idsProyek;
            }
        }

        // 2. Fallback: cek langsung kolom user/pegawai di tb_iki
        if ($userCol && !empty($iki->{$userCol})) {
            return [(int) $iki->{$userCol}];
        }

        // 3. Fallback: cek relasi tb_iki -> tb_rk_anggota
        if (Schema::hasTable('tb_rk_anggota')) {
            $fkRkAnggota = $this->resolveColumn('tb_iki', ['id_rk_anggota', 'rk_anggota_id']);
            $rkAnggotaUserCol = $this->resolveColumn('tb_rk_anggota', ['user_id', 'pegawai_id', 'id_user', 'id_pegawai']);
            $rkAnggotaPkCol = $this->resolveColumn('tb_rk_anggota', ['id', 'id_rk_anggota'], 'id');

            if ($fkRkAnggota && $rkAnggotaUserCol && !empty($iki->{$fkRkAnggota})) {
                $ids = DB::table('tb_rk_anggota')
                    ->where($rkAnggotaPkCol, $iki->{$fkRkAnggota})
                    ->whereNotNull($rkAnggotaUserCol)
                    ->pluck($rkAnggotaUserCol)
                    ->map(fn ($v) => (int) $v)
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($ids)) {
                    return $ids;
                }
            }
        }

        return null;
    }

    private function getTranslokColumnMap(): array
    {
        $ktCols = Schema::hasTable('tb_kegiatan_translok')
            ? Schema::getColumnListing('tb_kegiatan_translok')
            : [];

        $namaCol = $this->resolveColumn('tb_kegiatan_translok', [
            'ur_giat',
            'nama_kegiatan',
            'nama_translok',
            'nama_kegiatan_translok',
            'judul_kegiatan',
            'judul',
            'nama',
            'kegiatan',
            'uraian',
            'keterangan',
        ]);

        if ($namaCol === null && !empty($ktCols)) {
            $ignored = ['id', 'tahun', 'tim_id', 'kegiatan_id', 'created_by', 'updated_by', 'status', 'is_active', 'created_at', 'updated_at', 'deleted_at'];
            foreach ($ktCols as $col) {
                if (!in_array($col, $ignored, true) && !str_ends_with($col, '_id') && !str_starts_with($col, 'tanggal_')) {
                    $namaCol = $col;
                    break;
                }
            }
        }

        return [
            'fk_kegiatan' => $this->resolveColumn('tb_translok_alokasi', [
                'kegiatan_translok_id',
                'translok_id',
                'kegiatan_id',
                'id_kegiatan_translok',
                'id_translok',
            ], 'kegiatan_id'),
            'pemberi' => $this->resolveColumn('tb_translok_alokasi', [
                'dialokasikan_oleh',
                'ditugaskan_oleh',
                'created_by',
                'user_id',
            ]),
            'catatan' => $this->resolveColumn('tb_translok_alokasi', [
                'catatan',
                'catatan_penugasan',
                'keterangan',
            ]),
            'jumlah_hari' => $this->resolveColumn('tb_translok_alokasi', [
                'jumlah_hari',
                'alokasi_hari',
                'total_hari',
                'jml_hari',
                'volume_hari',
                'hari',
                'volume',
            ]),
            'kt_tim_id' => $this->resolveColumn('tb_kegiatan_translok', [
                'tim_id',
                'id_tim',
            ]),
            'kt_kegiatan_id' => $this->resolveColumn('tb_kegiatan_translok', [
                'kegiatan_id',
                'id_kegiatan',
            ]),
            'nama' => $namaCol,
            'uraian' => $this->resolveColumn('tb_kegiatan_translok', [
                'uraian_kegiatan',
                'uraian',
                'deskripsi',
                'keterangan',
            ]),
            'lokasi' => $this->resolveColumn('tb_kegiatan_translok', [
                'lokasi',
                'tujuan',
                'tempat',
                'wilayah',
            ]),
            'tgl_mulai' => $this->resolveColumn('tb_kegiatan_translok', [
                'tanggal_mulai',
                'tgl_mulai',
                'mulai',
                'tanggal',
            ]),
            'tgl_selesai' => $this->resolveColumn('tb_kegiatan_translok', [
                'tanggal_selesai',
                'tgl_selesai',
                'selesai',
                'tanggal',
            ]),
            'status_kegiatan' => $this->resolveColumn('tb_kegiatan_translok', [
                'status',
                'status_kegiatan',
            ]),
        ];
    }

    /**
     * Builder dasar query translok yang aman terhadap variasi nama kolom.
     */
    private function buildTranslokBaseQuery(array $cols)
    {
        $fkCol = $cols['fk_kegiatan'];
        $hasKtKegRef = !empty($cols['kt_kegiatan_id']) && Schema::hasTable('tb_kegiatan');

        $query = DB::table('tb_translok_alokasi as ta')
            ->join('tb_kegiatan_translok as kt', 'kt.id', '=', "ta.{$fkCol}")
            ->join('users as penerima', 'penerima.id', '=', 'ta.pegawai_id');

        if ($hasKtKegRef) {
            $query->leftJoin('tb_kegiatan as kref', 'kref.id', '=', "kt.{$cols['kt_kegiatan_id']}");
            $query->leftJoin('tb_iki as iki', 'iki.id', '=', 'kref.id_iki');
        }

        if (!empty($cols['kt_tim_id'])) {
            $query->leftJoin('tb_tim as t', 't.id', '=', "kt.{$cols['kt_tim_id']}");
        } elseif ($hasKtKegRef) {
            $query->leftJoin('tb_tim as t', 't.id', '=', 'kref.tim_id');
        }

        if (!empty($cols['pemberi'])) {
            $query->leftJoin('users as pemberi', 'pemberi.id', '=', "ta.{$cols['pemberi']}");
        }

        $namaExpr = !empty($cols['nama'])
            ? "kt.{$cols['nama']}"
            : ($hasKtKegRef ? 'kref.nama_kegiatan' : "'Kegiatan Translok'");

        $uraianExpr = !empty($cols['uraian'])
            ? "kt.{$cols['uraian']}"
            : ($hasKtKegRef ? 'kref.uraian_kegiatan' : 'NULL');

        $lokasiExpr = !empty($cols['lokasi'])
            ? "kt.{$cols['lokasi']}"
            : ($hasKtKegRef ? 'kref.lokasi' : 'NULL');

        $tglMulaiExpr = !empty($cols['tgl_mulai'])
            ? "kt.{$cols['tgl_mulai']}"
            : ($hasKtKegRef ? 'kref.tanggal_mulai' : 'DATE(ta.created_at)');

        $tglSelesaiExpr = !empty($cols['tgl_selesai'])
            ? "kt.{$cols['tgl_selesai']}"
            : ($hasKtKegRef ? 'kref.tanggal_selesai' : $tglMulaiExpr);

        $hasTim = !empty($cols['kt_tim_id']) || $hasKtKegRef;

        $query->select(
            'ta.id',
            DB::raw("'translok' as jenis_penugasan"),
            "ta.{$fkCol} as kegiatan_id",
            !empty($cols['pemberi']) ? "ta.{$cols['pemberi']} as ditugaskan_oleh" : DB::raw('NULL as ditugaskan_oleh'),
            'ta.pegawai_id as ditugaskan_kepada',
            'ta.status',
            !empty($cols['catatan']) ? "ta.{$cols['catatan']} as catatan_penugasan" : DB::raw('NULL as catatan_penugasan'),
            'ta.created_at as waktu_penugasan',
            DB::raw('NULL as reminded_h1_day_at'),
            DB::raw('NULL as reminded_h1_hour_at'),
            'ta.created_at',
            'ta.updated_at',

            $hasKtKegRef ? 'kref.id_iki' : DB::raw('NULL as id_iki'),
            $hasKtKegRef ? 'iki.tahun as tahun_iki' : DB::raw('NULL as tahun_iki'),
            $hasKtKegRef ? 'iki.rencana_kinerja' : DB::raw('NULL as rencana_kinerja'),
            $hasKtKegRef ? 'iki.iki' : DB::raw('NULL as iki'),

            DB::raw("{$namaExpr} as nama_kegiatan"),
            DB::raw("{$uraianExpr} as uraian_kegiatan"),
            DB::raw("{$lokasiExpr} as lokasi"),
            DB::raw("{$tglMulaiExpr} as tanggal_mulai"),
            DB::raw("{$tglSelesaiExpr} as tanggal_selesai"),
            DB::raw('NULL as volume_jam'),
            DB::raw('NULL as jam_mulai'),
            DB::raw('NULL as jam_selesai'),
            !empty($cols['status_kegiatan']) ? "kt.{$cols['status_kegiatan']} as status_kegiatan" : DB::raw("'proses' as status_kegiatan"),
            DB::raw("'luar_dinas' as status_dinas"),

            !empty($cols['jumlah_hari']) ? "ta.{$cols['jumlah_hari']} as jumlah_hari" : DB::raw('NULL as jumlah_hari'),

            $hasTim ? 't.nama_tim' : DB::raw('NULL as nama_tim'),
            $hasTim ? 't.ketua_id' : DB::raw('NULL as ketua_id'),
            'penerima.name as nama_pegawai',
            !empty($cols['pemberi']) ? 'pemberi.name as nama_pemberi_tugas' : DB::raw('NULL as nama_pemberi_tugas')
        );

        return [$query, $namaExpr, $lokasiExpr, $hasTim];
    }

    /**
     * Memeriksa apakah pengguna merupakan anggota tim atau ketua tim tersebut.
     */
    private function isPesertaTimSah($tim, $userId): bool
    {
        if (!$tim) {
            return false;
        }

        if ((int) $tim->ketua_id === (int) $userId) {
            return true;
        }

        return DB::table('tb_anggota_tim')
            ->where('tim_id', $tim->id)
            ->where('pegawai_id', $userId)
            ->exists();
    }

    /**
     * ======================================================
     * DAFTAR PENUGASAN (REGULER + TRANSLOK)
     * ======================================================
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user();
            $role = $user->role ?? '';

            if (!in_array($role, [
                'super_admin',
                'pimpinan',
                'operator',
                'ketua_tim',
                'pegawai'
            ], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk melihat penugasan.'
                ], 403);
            }

            $jenisFilter = strtolower(trim((string) $request->query('jenis', '')));
            $dataReguler = collect();
            $dataTranslok = collect();

            // 1. QUERY PENUGASAN REGULER (tb_penugasan -> tb_kegiatan)
            if ($jenisFilter === '' || $jenisFilter === 'reguler') {
                $queryReguler = DB::table('tb_penugasan as p')
                    ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
                    ->leftJoin('tb_iki as iki', 'iki.id', '=', 'k.id_iki')
                    ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
                    ->join('users as penerima', 'penerima.id', '=', 'p.ditugaskan_kepada')
                    ->join('users as pemberi', 'pemberi.id', '=', 'p.ditugaskan_oleh');

                $rkChain = $this->applyIkiToRkKetuaJoins($queryReguler, 'iki');

                $queryReguler->select(array_merge([
                    'p.id',
                    DB::raw("'reguler' as jenis_penugasan"),
                    'p.kegiatan_id',
                    'p.ditugaskan_oleh',
                    'p.ditugaskan_kepada',
                    'p.status',
                    'p.catatan_penugasan',
                    'p.waktu_penugasan',
                    'p.reminded_h1_day_at',
                    'p.reminded_h1_hour_at',
                    'p.created_at',
                    'p.updated_at',

                    'k.id_iki',
                    'iki.tahun as tahun_iki',
                    'iki.rencana_kinerja',
                    'iki.iki',

                    'k.nama_kegiatan',
                    'k.uraian_kegiatan',
                    'k.lokasi',
                    'k.tanggal_mulai',
                    'k.tanggal_selesai',
                    'k.volume_jam',
                    'k.jam_mulai',
                    'k.jam_selesai',
                    'k.status as status_kegiatan',
                    'k.status_dinas',

                    DB::raw('NULL as jumlah_hari'),

                    't.nama_tim',
                    'penerima.name as nama_pegawai',
                    'pemberi.name as nama_pemberi_tugas'
                ], $rkChain['selects']));

                if ($role === 'ketua_tim') {
                    $queryReguler->where(function ($q) use ($user) {
                        $q->where('t.ketua_id', $user->id)
                            ->orWhere('p.ditugaskan_kepada', $user->id);
                    });
                } elseif ($role === 'pegawai') {
                    $queryReguler->where('p.ditugaskan_kepada', $user->id);
                }

                if ($request->filled('kegiatan_id')) {
                    $queryReguler->where('p.kegiatan_id', $request->kegiatan_id);
                }

                if ($request->filled('status')) {
                    $queryReguler->where('p.status', $request->status);
                }

                if ($request->filled('tahun')) {
                    $queryReguler->where('iki.tahun', $request->tahun);
                }

                if ($request->filled('id_rk_ketua') && $rkChain['joined_rk_ketua']) {
                    $queryReguler->where('rkk.id_rk_ketua', $request->id_rk_ketua);
                }

                if ($request->filled('id_iku') && $rkChain['joined_rk_ketua']) {
                    $queryReguler->where('rkk.id_iku', $request->id_iku);
                }

                if ($request->filled('search')) {
                    $search = $request->search;
                    $queryReguler->where(function ($q) use ($search, $rkChain) {
                        $q->where('k.nama_kegiatan', 'like', "%{$search}%")
                            ->orWhere('k.lokasi', 'like', "%{$search}%")
                            ->orWhere('t.nama_tim', 'like', "%{$search}%")
                            ->orWhere('penerima.name', 'like', "%{$search}%")
                            ->orWhere('iki.iki', 'like', "%{$search}%");

                        if ($rkChain['joined_rk_ketua']) {
                            $q->orWhere('rkk.rk_ketua', 'like', "%{$search}%");
                        }
                    });
                }

                $dataReguler = $queryReguler->get();
            }

            // 2. QUERY ALOKASI TRANSLOK (tb_translok_alokasi -> tb_kegiatan_translok)
            if (($jenisFilter === '' || $jenisFilter === 'translok')
                && Schema::hasTable('tb_translok_alokasi')
                && Schema::hasTable('tb_kegiatan_translok')
            ) {
                $cols = $this->getTranslokColumnMap();
                $fkCol = $cols['fk_kegiatan'];

                [$queryTranslok, $namaExpr, $lokasiExpr, $hasTim] = $this->buildTranslokBaseQuery($cols);

                if ($role === 'ketua_tim') {
                    $queryTranslok->where(function ($q) use ($user, $hasTim) {
                        $q->where('ta.pegawai_id', $user->id);
                        if ($hasTim) {
                            $q->orWhere('t.ketua_id', $user->id);
                        }
                    });
                } elseif ($role === 'pegawai') {
                    $queryTranslok->where('ta.pegawai_id', $user->id);
                }

                if ($request->filled('kegiatan_id')) {
                    $queryTranslok->where("ta.{$fkCol}", $request->kegiatan_id);
                }

                if ($request->filled('status')) {
                    if ($request->status === 'proses') {
                        $queryTranslok->whereIn('ta.status', ['proses', 'draft', 'final', 'disetujui']);
                    } else {
                        $queryTranslok->where('ta.status', $request->status);
                    }
                }

                if ($request->filled('tahun') && !empty($cols['kt_kegiatan_id']) && Schema::hasTable('tb_kegiatan')) {
                    $queryTranslok->where('iki.tahun', $request->tahun);
                }

                if ($request->filled('search')) {
                    $search = $request->search;
                    $queryTranslok->where(function ($q) use ($search, $namaExpr, $lokasiExpr, $hasTim) {
                        $q->whereRaw("{$namaExpr} LIKE ?", ["%{$search}%"])
                            ->orWhere('penerima.name', 'like', "%{$search}%");

                        if ($hasTim) {
                            $q->orWhere('t.nama_tim', 'like', "%{$search}%");
                        }
                        if ($lokasiExpr !== 'NULL') {
                            $q->orWhereRaw("{$lokasiExpr} LIKE ?", ["%{$search}%"]);
                        }
                    });
                }

                $dataTranslok = $queryTranslok->get();
            }

            // 3. GABUNGKAN & URUTKAN TERBARU
            $data = $dataReguler
                ->concat($dataTranslok)
                ->sortByDesc('created_at')
                ->values();

            return response()->json([
                'success' => true,
                'message' => 'Daftar penugasan berhasil diambil.',
                'data' => $data
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil data penugasan: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * ======================================================
     * DAFTAR PEGAWAI YANG TERSEDIA (ANGGOTA + KETUA TIM + FILTER RK/IKU)
     * ======================================================
     */
    public function pegawaiTersedia(Request $request)
    {
        try {
            $user = $request->user();

            if (($user->role ?? '') !== 'ketua_tim') {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya Ketua Tim yang dapat melihat daftar pegawai tersedia.'
                ], 403);
            }

            $validator = Validator::make(
                $request->all(),
                [
                    'kegiatan_id' => [
                        'required',
                        'integer',
                        'exists:tb_kegiatan,id'
                    ]
                ],
                [
                    'kegiatan_id.required' => 'Kegiatan wajib dipilih.',
                    'kegiatan_id.integer' => 'ID kegiatan tidak valid.',
                    'kegiatan_id.exists' => 'Kegiatan tidak ditemukan.'
                ]
            );

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data tidak valid.',
                    'errors' => $validator->errors()
                ], 422);
            }

            $kegiatan = DB::table('tb_kegiatan')
                ->where('id', $request->kegiatan_id)
                ->first();

            if (!$kegiatan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Kegiatan tidak ditemukan.'
                ], 404);
            }

            $tim = DB::table('tb_tim')
                ->where('id', $kegiatan->tim_id)
                ->first();

            if (!$tim || (int) $tim->ketua_id !== (int) $user->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda hanya dapat memilih pegawai dari kegiatan tim yang Anda pimpin.'
                ], 403);
            }

            $queryKandidat = DB::table('users as u')
                ->where('u.status', 'aktif')
                ->where(function ($q) use ($kegiatan, $tim) {
                    $q->where('u.id', $tim->ketua_id)
                        ->orWhereExists(function ($sub) use ($kegiatan) {
                            $sub->select(DB::raw(1))
                                ->from('tb_anggota_tim as a')
                                ->whereColumn('a.pegawai_id', 'u.id')
                                ->where('a.tim_id', $kegiatan->tim_id);
                        });
                });

            // Filter hanya pegawai yang terelasi dengan IKI / RK dari kegiatan (jika ada)
            $allowedPegawaiIds = $this->getAllowedPegawaiIdsByIki($kegiatan->id_iki ?? null);
            if ($allowedPegawaiIds !== null) {
                $queryKandidat->whereIn('u.id', $allowedPegawaiIds);
            }

            $kandidatTim = $queryKandidat
                ->select(
                    'u.id',
                    'u.name'
                )
                ->orderBy('u.name')
                ->get();

            $pegawaiTersedia = $kandidatTim->filter(function ($pegawai) use ($kegiatan) {
                if ($this->pegawaiSudahDitugaskanUntukKegiatan(
                    $pegawai->id,
                    $kegiatan->id
                )) {
                    return false;
                }

                return !$this->pegawaiMemilikiBentrok(
                    $pegawai->id,
                    $kegiatan
                );
            })->values();

            return response()->json([
                'success' => true,
                'message' => 'Daftar pegawai tersedia berhasil diambil.',
                'data' => $pegawaiTersedia
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil daftar pegawai tersedia.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * DETAIL PENUGASAN (REGULER & TRANSLOK)
     * ======================================================
     */
    public function show(Request $request, $id)
    {
        try {
            $user = $request->user();
            $jenis = strtolower(trim((string) $request->query('jenis', 'reguler')));

            $penugasan = ($jenis === 'translok')
                ? $this->getDetailTranslok($id)
                : $this->getDetailPenugasan($id);

            if (!$penugasan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data penugasan tidak ditemukan.'
                ], 404);
            }

            if (!$this->bolehMelihatPenugasan($user, $penugasan)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk melihat penugasan ini.'
                ], 403);
            }

            return response()->json([
                'success' => true,
                'message' => 'Detail penugasan berhasil diambil.',
                'data' => $penugasan
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil detail penugasan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * TAMBAH PENUGASAN REGULER
     * ======================================================
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if (($user->role ?? '') !== 'ketua_tim') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Ketua Tim yang dapat membuat penugasan.'
            ], 403);
        }

        $validator = Validator::make(
            $request->all(),
            [
                'kegiatan_id' => [
                    'required',
                    'integer',
                    'exists:tb_kegiatan,id'
                ],
                'ditugaskan_kepada' => [
                    'required',
                    'integer',
                    'exists:users,id'
                ],
                'catatan_penugasan' => [
                    'nullable',
                    'string'
                ]
            ],
            [
                'kegiatan_id.required' => 'Kegiatan wajib dipilih.',
                'kegiatan_id.integer' => 'ID kegiatan tidak valid.',
                'kegiatan_id.exists' => 'Kegiatan tidak ditemukan.',
                'ditugaskan_kepada.required' => 'Pegawai yang ditugaskan wajib dipilih.',
                'ditugaskan_kepada.integer' => 'ID pegawai tidak valid.',
                'ditugaskan_kepada.exists' => 'Pegawai tidak ditemukan.',
                'catatan_penugasan.string' => 'Catatan penugasan harus berupa teks.'
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data penugasan tidak valid.',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $validated = $validator->validated();

            $penugasanId = DB::transaction(function () use (
                $validated,
                $user
            ) {
                $kegiatan = DB::table('tb_kegiatan')
                    ->where('id', $validated['kegiatan_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$kegiatan) {
                    throw new \RuntimeException('KEGIATAN_TIDAK_DITEMUKAN');
                }

                $tim = DB::table('tb_tim')
                    ->where('id', $kegiatan->tim_id)
                    ->first();

                if (!$tim || (int) $tim->ketua_id !== (int) $user->id) {
                    throw new \RuntimeException('BUKAN_KETUA_TIM');
                }

                if (!$this->isPesertaTimSah($tim, $validated['ditugaskan_kepada'])) {
                    throw new \RuntimeException('BUKAN_ANGGOTA_TIM');
                }

                // Validasi tambahan: jika kegiatan memiliki IKI/RK yang terikat ke pegawai tertentu
                $allowedPegawaiIds = $this->getAllowedPegawaiIdsByIki($kegiatan->id_iki ?? null);
                if ($allowedPegawaiIds !== null && !in_array((int) $validated['ditugaskan_kepada'], $allowedPegawaiIds, true)) {
                    throw new \RuntimeException('TIDAK_SESUAI_IKI');
                }

                $pegawai = DB::table('users')
                    ->where('id', $validated['ditugaskan_kepada'])
                    ->lockForUpdate()
                    ->first();

                if (!$pegawai) {
                    throw new \RuntimeException('PEGAWAI_TIDAK_DITEMUKAN');
                }

                $sudahDitugaskan = $this->pegawaiSudahDitugaskanUntukKegiatan(
                    $pegawai->id,
                    $kegiatan->id
                );

                if ($sudahDitugaskan) {
                    throw new \RuntimeException('PENUGASAN_SUDAH_ADA');
                }

                if ($this->pegawaiMemilikiBentrok(
                    $pegawai->id,
                    $kegiatan
                )) {
                    throw new \RuntimeException('JADWAL_PEGAWAI_BENTROK');
                }

                $now = now();

                $id = DB::table('tb_penugasan')->insertGetId([
                    'kegiatan_id' => $kegiatan->id,
                    'ditugaskan_oleh' => $user->id,
                    'ditugaskan_kepada' => $validated['ditugaskan_kepada'],
                    'status' => 'proses',
                    'catatan_penugasan' => $validated['catatan_penugasan'] ?? null,
                    'waktu_penugasan' => $now,
                    'reminded_h1_day_at' => null,
                    'reminded_h1_hour_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now
                ]);

                DB::table('tb_kegiatan')
                    ->where('id', $kegiatan->id)
                    ->update([
                        'status' => 'proses',
                        'updated_at' => $now
                    ]);

                return $id;
            });

            $data = $this->getDetailPenugasan($penugasanId);

            app()->terminating(function () use ($data) {
                try {
                    $this->notifyPegawaiPenugasanBaru($data);
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Penugasan berhasil dibuat.',
                'data' => $data
            ], 201);

        } catch (\RuntimeException $e) {
            $messages = [
                'KEGIATAN_TIDAK_DITEMUKAN' => [
                    'Kegiatan tidak ditemukan.',
                    404
                ],
                'BUKAN_KETUA_TIM' => [
                    'Anda hanya dapat memberikan penugasan untuk kegiatan tim yang Anda pimpin.',
                    403
                ],
                'BUKAN_ANGGOTA_TIM' => [
                    'Pengguna yang dipilih bukan anggota maupun ketua tim kegiatan tersebut.',
                    422
                ],
                'TIDAK_SESUAI_IKI' => [
                    'Pegawai yang dipilih tidak termasuk dalam RK/IKU kegiatan ini.',
                    422
                ],
                'PEGAWAI_TIDAK_DITEMUKAN' => [
                    'Pegawai tidak ditemukan.',
                    404
                ],
                'PENUGASAN_SUDAH_ADA' => [
                    'Pegawai tersebut sudah mendapatkan penugasan untuk kegiatan ini.',
                    409
                ],
                'JADWAL_PEGAWAI_BENTROK' => [
                    'Pegawai tersebut sudah memiliki penugasan pada tanggal atau jam yang bertabrakan.',
                    409
                ]
            ];

            if (isset($messages[$e->getMessage()])) {
                return response()->json([
                    'success' => false,
                    'message' => $messages[$e->getMessage()][0]
                ], $messages[$e->getMessage()][1]);
            }

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat membuat penugasan.'
            ], 500);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat membuat penugasan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * UPDATE PENUGASAN REGULER
     * ======================================================
     */
    public function update(Request $request, $id)
    {
        try {
            $user = $request->user();

            $penugasan = DB::table('tb_penugasan as p')
                ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
                ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
                ->where('p.id', $id)
                ->select(
                    'p.*',
                    'k.tim_id',
                    'k.id_iki',
                    'k.tanggal_mulai',
                    'k.tanggal_selesai',
                    'k.volume_jam',
                    'k.jam_mulai',
                    'k.jam_selesai',
                    't.ketua_id'
                )
                ->first();

            if (!$penugasan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data penugasan tidak ditemukan.'
                ], 404);
            }

            if (
                ($user->role ?? '') !== 'ketua_tim' ||
                (int) $penugasan->ketua_id !== (int) $user->id
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk mengubah penugasan ini.'
                ], 403);
            }

            $pegawaiIdLama = $penugasan->ditugaskan_kepada;

            $validator = Validator::make(
                $request->all(),
                [
                    'ditugaskan_kepada' => [
                        'sometimes',
                        'required',
                        'integer',
                        'exists:users,id'
                    ],
                    'catatan_penugasan' => [
                        'sometimes',
                        'nullable',
                        'string'
                    ]
                ],
                [
                    'ditugaskan_kepada.required' => 'Pegawai yang ditugaskan wajib dipilih.',
                    'ditugaskan_kepada.integer' => 'ID pegawai tidak valid.',
                    'ditugaskan_kepada.exists' => 'Pegawai tidak ditemukan.',
                    'catatan_penugasan.string' => 'Catatan penugasan harus berupa teks.'
                ]
            );

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data penugasan tidak valid.',
                    'errors' => $validator->errors()
                ], 422);
            }

            $validated = $validator->validated();

            if (empty($validated)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tidak ada data yang diperbarui.'
                ], 422);
            }

            $pegawaiDiganti = false;

            if (array_key_exists('ditugaskan_kepada', $validated)) {
                $pegawaiDiganti = (int) $validated['ditugaskan_kepada'] !== (int) $pegawaiIdLama;

                $memilikiLaporan = DB::table('tb_laporan_kegiatan')
                    ->where('penugasan_id', $id)
                    ->exists();

                if ($memilikiLaporan) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Penerima penugasan tidak dapat diganti karena sudah memiliki laporan.'
                    ], 409);
                }

                $timObj = (object) [
                    'id' => $penugasan->tim_id,
                    'ketua_id' => $penugasan->ketua_id,
                ];

                if (!$this->isPesertaTimSah($timObj, $validated['ditugaskan_kepada'])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pengguna yang dipilih bukan anggota maupun ketua tim kegiatan tersebut.'
                    ], 422);
                }

                $allowedPegawaiIds = $this->getAllowedPegawaiIdsByIki($penugasan->id_iki ?? null);
                if ($allowedPegawaiIds !== null && !in_array((int) $validated['ditugaskan_kepada'], $allowedPegawaiIds, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pegawai yang dipilih tidak termasuk dalam RK/IKU kegiatan ini.'
                    ], 422);
                }

                $duplikat = DB::table('tb_penugasan')
                    ->where('kegiatan_id', $penugasan->kegiatan_id)
                    ->where('ditugaskan_kepada', $validated['ditugaskan_kepada'])
                    ->where('id', '!=', $id)
                    ->exists();

                if ($duplikat) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pegawai tersebut sudah mendapatkan penugasan untuk kegiatan ini.'
                    ], 409);
                }

                $pegawai = DB::table('users')
                    ->where('id', $validated['ditugaskan_kepada'])
                    ->first();

                if (!$pegawai) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pegawai tidak ditemukan.'
                    ], 404);
                }

                $kegiatanSaatIni = (object) [
                    'id' => $penugasan->kegiatan_id,
                    'tanggal_mulai' => $penugasan->tanggal_mulai,
                    'tanggal_selesai' => $penugasan->tanggal_selesai,
                    'volume_jam' => $penugasan->volume_jam,
                    'jam_mulai' => $penugasan->jam_mulai,
                    'jam_selesai' => $penugasan->jam_selesai
                ];

                if ($this->pegawaiMemilikiBentrok(
                    $pegawai->id,
                    $kegiatanSaatIni,
                    $id
                )) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pegawai tersebut sudah memiliki penugasan pada tanggal atau jam yang bertabrakan.'
                    ], 409);
                }
            }

            $update = [];

            if (array_key_exists('ditugaskan_kepada', $validated)) {
                $update['ditugaskan_kepada'] = $validated['ditugaskan_kepada'];

                if ($pegawaiDiganti) {
                    $update['reminded_h1_day_at'] = null;
                    $update['reminded_h1_hour_at'] = null;
                }
            }

            if (array_key_exists('catatan_penugasan', $validated)) {
                $update['catatan_penugasan'] = $validated['catatan_penugasan'];
            }

            $update['updated_at'] = now();

            DB::table('tb_penugasan')
                ->where('id', $id)
                ->update($update);

            $data = $this->getDetailPenugasan($id);

            if ($pegawaiDiganti) {
                $pegawaiIdBaru = $validated['ditugaskan_kepada'];

                app()->terminating(function () use ($data, $pegawaiIdLama, $pegawaiIdBaru) {
                    try {
                        $this->notifyPengalihanPenugasan($data, $pegawaiIdLama, $pegawaiIdBaru);
                    } catch (Throwable $e) {
                        report($e);
                    }
                });
            }

            return response()->json([
                'success' => true,
                'message' => 'Penugasan berhasil diperbarui.',
                'data' => $data
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memperbarui penugasan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * HAPUS PENUGASAN REGULER
     * ======================================================
     */
    public function destroy(Request $request, $id)
    {
        try {
            $user = $request->user();

            $penugasan = DB::table('tb_penugasan as p')
                ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
                ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
                ->where('p.id', $id)
                ->select(
                    'p.id',
                    'p.kegiatan_id',
                    't.ketua_id'
                )
                ->first();

            if (!$penugasan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data penugasan tidak ditemukan.'
                ], 404);
            }

            if (
                ($user->role ?? '') !== 'ketua_tim' ||
                (int) $penugasan->ketua_id !== (int) $user->id
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk menghapus penugasan ini.'
                ], 403);
            }

            $memilikiLaporan = DB::table('tb_laporan_kegiatan')
                ->where('penugasan_id', $id)
                ->exists();

            if ($memilikiLaporan) {
                return response()->json([
                    'success' => false,
                    'message' => 'Penugasan tidak dapat dihapus karena sudah memiliki laporan kegiatan.'
                ], 409);
            }

            DB::transaction(function () use ($id, $penugasan) {
                DB::table('tb_penugasan')
                    ->where('id', $id)
                    ->delete();

                $sisaPenugasan = DB::table('tb_penugasan')
                    ->where('kegiatan_id', $penugasan->kegiatan_id)
                    ->get(['status']);

                if ($sisaPenugasan->isEmpty()) {
                    $statusKegiatan = 'baru';
                } elseif ($sisaPenugasan->contains(function ($item) {
                    return $item->status !== 'selesai';
                })) {
                    $statusKegiatan = 'proses';
                } else {
                    $statusKegiatan = 'selesai';
                }

                DB::table('tb_kegiatan')
                    ->where('id', $penugasan->kegiatan_id)
                    ->update([
                        'status' => $statusKegiatan,
                        'updated_at' => now()
                    ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Penugasan berhasil dihapus.'
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat menghapus penugasan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * HELPER NOTIFIKASI WHATSAPP
     * ======================================================
     */
    private function getKontakPegawai($userId)
    {
        return DB::table('users')
            ->where('id', $userId)
            ->select('name', 'no_hp')
            ->first();
    }

    private function formatWaktuKegiatan($penugasan): string
    {
        if (!empty($penugasan->jam_mulai) && !empty($penugasan->jam_selesai)) {
            return "{$penugasan->jam_mulai} - {$penugasan->jam_selesai} WIB ({$penugasan->volume_jam} Jam)";
        }

        return "{$penugasan->volume_jam} Jam";
    }

    private function notifyPegawaiPenugasanBaru($penugasan)
    {
        if (!$penugasan) {
            return;
        }

        $pegawai = $this->getKontakPegawai($penugasan->ditugaskan_kepada);

        if (!$pegawai || empty($pegawai->no_hp)) {
            return;
        }

        $catatan = !empty($penugasan->catatan_penugasan) ? $penugasan->catatan_penugasan : '-';
        $waktu   = $this->formatWaktuKegiatan($penugasan);

        $pesan = "*PEMBERITAHUAN PENUGASAN BARU*\n\n"
            . "Halo *{$pegawai->name}*,\n"
            . "Anda mendapatkan penugasan baru dari *{$penugasan->nama_pemberi_tugas}* (Ketua {$penugasan->nama_tim}):\n\n"
            . "• *Kegiatan:* {$penugasan->nama_kegiatan}\n"
            . "• *Lokasi:* {$penugasan->lokasi}\n"
            . "• *Tanggal:* {$penugasan->tanggal_mulai} s/d {$penugasan->tanggal_selesai}\n"
            . "• *Waktu/Volume:* {$waktu}\n"
            . "• *Catatan:* {$catatan}\n\n"
            . "Silakan buka aplikasi untuk melihat detail dan melaksanakan tugas.";

        $this->sendWhatsApp($pegawai->no_hp, $pesan);
    }

    private function notifyPengalihanPenugasan($penugasan, $pegawaiIdLama, $pegawaiIdBaru)
    {
        if (!$penugasan) {
            return;
        }

        $pegawaiLama = $this->getKontakPegawai($pegawaiIdLama);
        $pegawaiBaru = $this->getKontakPegawai($pegawaiIdBaru);

        $namaPegawaiBaru = $pegawaiBaru ? $pegawaiBaru->name : 'Pegawai lain';
        $catatan         = !empty($penugasan->catatan_penugasan) ? $penugasan->catatan_penugasan : '-';
        $waktu           = $this->formatWaktuKegiatan($penugasan);

        if ($pegawaiLama && !empty($pegawaiLama->no_hp)) {
            $pesanPegawaiLama = "*PEMBERITAHUAN PENGALIHAN PENUGASAN*\n\n"
                . "Halo *{$pegawaiLama->name}*,\n"
                . "Penugasan berikut batal dibebankan kepada Anda dan telah dialihkan oleh Ketua Tim ke *{$namaPegawaiBaru}*:\n\n"
                . "• *Kegiatan:* {$penugasan->nama_kegiatan}\n"
                . "• *Tim:* {$penugasan->nama_tim}\n"
                . "• *Lokasi:* {$penugasan->lokasi}\n"
                . "• *Tanggal:* {$penugasan->tanggal_mulai} s/d {$penugasan->tanggal_selesai}\n\n"
                . "Terima kasih atas perhatiannya.";

            $this->sendWhatsApp($pegawaiLama->no_hp, $pesanPegawaiLama);
        }

        if ($pegawaiBaru && !empty($pegawaiBaru->no_hp)) {
            $pesanPegawaiBaru = "*PEMBERITAHUAN PENUGASAN DIALIHKAN*\n\n"
                . "Halo *{$pegawaiBaru->name}*,\n"
                . "Anda mendapatkan penugasan yang dialihkan oleh *{$penugasan->nama_pemberi_tugas}* (Ketua {$penugasan->nama_tim}):\n\n"
                . "• *Kegiatan:* {$penugasan->nama_kegiatan}\n"
                . "• *Lokasi:* {$penugasan->lokasi}\n"
                . "• *Tanggal:* {$penugasan->tanggal_mulai} s/d {$penugasan->tanggal_selesai}\n"
                . "• *Waktu/Volume:* {$waktu}\n"
                . "• *Catatan:* {$catatan}\n\n"
                . "Silakan buka aplikasi untuk melihat detail dan melaksanakan tugas.";

            $this->sendWhatsApp($pegawaiBaru->no_hp, $pesanPegawaiBaru);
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
     * CEK APAKAH PEGAWAI SUDAH DITUGASKAN PADA KEGIATAN
     * ======================================================
     */
    private function pegawaiSudahDitugaskanUntukKegiatan(
        $pegawaiId,
        $kegiatanId
    ): bool {
        return DB::table('tb_penugasan')
            ->where('kegiatan_id', $kegiatanId)
            ->where('ditugaskan_kepada', $pegawaiId)
            ->exists();
    }

    /**
     * ======================================================
     * PEMERIKSAAN BENTROK JADWAL PEGAWAI
     * (Cek ke tb_penugasan DAN tb_translok_alokasi + tb_kegiatan_translok)
     * ======================================================
     */
    private function pegawaiMemilikiBentrok(
        $pegawaiId,
        $kegiatan,
        $excludePenugasanId = null
    ): bool {
        $volumeBaru = (float) ($kegiatan->volume_jam ?? 0);

        $jamBaruTidakLengkap =
            empty($kegiatan->jam_mulai) ||
            empty($kegiatan->jam_selesai);

        $queryPenugasan = DB::table('tb_penugasan as p')
            ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
            ->where('p.ditugaskan_kepada', $pegawaiId)
            ->where('p.status', 'proses')
            ->where('k.tanggal_mulai', '<=', $kegiatan->tanggal_selesai)
            ->where('k.tanggal_selesai', '>=', $kegiatan->tanggal_mulai);

        if ($excludePenugasanId !== null) {
            $queryPenugasan->where('p.id', '!=', $excludePenugasanId);
        }

        if ($volumeBaru >= 8 || $jamBaruTidakLengkap) {
            $bentrokPenugasan = $queryPenugasan->exists();
        } else {
            $queryPenugasan->where(function ($q) use ($kegiatan) {
                $q->where('k.volume_jam', '>=', 8)
                    ->orWhereNull('k.jam_mulai')
                    ->orWhereNull('k.jam_selesai')
                    ->orWhere(function ($jam) use ($kegiatan) {
                        $jam->where('k.volume_jam', '<', 8)
                            ->whereNotNull('k.jam_mulai')
                            ->whereNotNull('k.jam_selesai')
                            ->where('k.jam_mulai', '<', $kegiatan->jam_selesai)
                            ->where('k.jam_selesai', '>', $kegiatan->jam_mulai);
                    });
            });

            $bentrokPenugasan = $queryPenugasan->exists();
        }

        if ($bentrokPenugasan) {
            return true;
        }

        if (!Schema::hasTable('tb_translok_alokasi') || !Schema::hasTable('tb_kegiatan_translok')) {
            return false;
        }

        $cols = $this->getTranslokColumnMap();
        $fkCol = $cols['fk_kegiatan'];
        $statusKegCol = $cols['status_kegiatan'];
        $hasKtKegRef = !empty($cols['kt_kegiatan_id']) && Schema::hasTable('tb_kegiatan');

        $tglMulaiExpr = !empty($cols['tgl_mulai'])
            ? "kt.{$cols['tgl_mulai']}"
            : ($hasKtKegRef ? 'kref.tanggal_mulai' : null);

        $tglSelesaiExpr = !empty($cols['tgl_selesai'])
            ? "kt.{$cols['tgl_selesai']}"
            : ($hasKtKegRef ? 'kref.tanggal_selesai' : $tglMulaiExpr);

        if (!$tglMulaiExpr || !$tglSelesaiExpr) {
            return false;
        }

        $queryTranslok = DB::table('tb_translok_alokasi as ta')
            ->join('tb_kegiatan_translok as kt', 'kt.id', '=', "ta.{$fkCol}")
            ->where('ta.pegawai_id', $pegawaiId)
            ->whereIn('ta.status', ['draft', 'final'])
            ->whereRaw("{$tglMulaiExpr} <= ?", [$kegiatan->tanggal_selesai])
            ->whereRaw("{$tglSelesaiExpr} >= ?", [$kegiatan->tanggal_mulai]);

        if ($hasKtKegRef) {
            $queryTranslok->leftJoin('tb_kegiatan as kref', 'kref.id', '=', "kt.{$cols['kt_kegiatan_id']}");
        }

        if ($statusKegCol) {
            $queryTranslok->where("kt.{$statusKegCol}", '!=', 'dibatalkan');
        }

        return $queryTranslok->exists();
    }

    /**
     * ======================================================
     * DETAIL PENUGASAN REGULER
     * ======================================================
     */
    private function getDetailPenugasan($id)
    {
        $query = DB::table('tb_penugasan as p')
            ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
            ->leftJoin('tb_iki as iki', 'iki.id', '=', 'k.id_iki')
            ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
            ->join('users as penerima', 'penerima.id', '=', 'p.ditugaskan_kepada')
            ->join('users as pemberi', 'pemberi.id', '=', 'p.ditugaskan_oleh');

        $rkChain = $this->applyIkiToRkKetuaJoins($query, 'iki');

        return $query
            ->where('p.id', $id)
            ->select(array_merge([
                'p.id',
                DB::raw("'reguler' as jenis_penugasan"),
                'p.kegiatan_id',
                'p.ditugaskan_oleh',
                'p.ditugaskan_kepada',
                'p.status',
                'p.catatan_penugasan',
                'p.waktu_penugasan',
                'p.reminded_h1_day_at',
                'p.reminded_h1_hour_at',
                'p.created_at',
                'p.updated_at',

                'k.id_iki',
                'iki.tahun as tahun_iki',
                'iki.rencana_kinerja',
                'iki.iki',

                'k.nama_kegiatan',
                'k.uraian_kegiatan',
                'k.lokasi',
                'k.tanggal_mulai',
                'k.tanggal_selesai',
                'k.volume_jam',
                'k.jam_mulai',
                'k.jam_selesai',
                'k.status as status_kegiatan',
                'k.status_dinas',

                DB::raw('NULL as jumlah_hari'),

                't.nama_tim',
                't.ketua_id',
                'penerima.name as nama_pegawai',
                'pemberi.name as nama_pemberi_tugas'
            ], $rkChain['selects']))
            ->first();
    }

    /**
     * ======================================================
     * DETAIL ALOKASI TRANSLOK
     * ======================================================
     */
    private function getDetailTranslok($id)
    {
        if (!Schema::hasTable('tb_translok_alokasi') || !Schema::hasTable('tb_kegiatan_translok')) {
            return null;
        }

        $cols = $this->getTranslokColumnMap();
        [$query] = $this->buildTranslokBaseQuery($cols);

        return $query
            ->where('ta.id', $id)
            ->first();
    }

    /**
     * ======================================================
     * PEMERIKSAAN HAK AKSES DETAIL PENUGASAN
     * ======================================================
     */
    private function bolehMelihatPenugasan($user, $penugasan): bool
    {
        $role = $user->role ?? '';

        if (in_array($role, [
            'super_admin',
            'pimpinan',
            'operator'
        ], true)) {
            return true;
        }

        if ($role === 'ketua_tim') {
            return (int) ($penugasan->ketua_id ?? 0) === (int) $user->id
                || (int) $penugasan->ditugaskan_kepada === (int) $user->id;
        }

        if ($role === 'pegawai') {
            return (int) $penugasan->ditugaskan_kepada === (int) $user->id;
        }

        return false;
    }
}