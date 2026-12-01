<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Throwable;

class PenugasanController extends Controller
{
    /**
     * ======================================================
     * DAFTAR PENUGASAN
     * ======================================================
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user();
            $role = $user->role ?? '';

            $query = DB::table('tb_penugasan as p')
                ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
                ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
                ->join('users as penerima', 'penerima.id', '=', 'p.ditugaskan_kepada')
                ->join('users as pemberi', 'pemberi.id', '=', 'p.ditugaskan_oleh')
                ->select(
                    'p.id',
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

                    'k.nama_kegiatan',
                    'k.uraian_kegiatan',
                    'k.lokasi',
                    'k.tanggal_mulai',
                    'k.tanggal_selesai',
                    'k.volume_jam',
                    'k.jam_mulai',
                    'k.jam_selesai',
                    'k.status as status_kegiatan',

                    't.nama_tim',

                    'penerima.name as nama_pegawai',
                    'pemberi.name as nama_pemberi_tugas'
                );

            if ($role === 'ketua_tim') {
                $query->where('t.ketua_id', $user->id);

            } elseif ($role === 'pegawai') {
                $query->where('p.ditugaskan_kepada', $user->id);

            } elseif (!in_array($role, [
                'super_admin',
                'pimpinan',
                'operator'
            ], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk melihat penugasan.'
                ], 403);
            }

            if ($request->filled('kegiatan_id')) {
                $query->where('p.kegiatan_id', $request->kegiatan_id);
            }

            if ($request->filled('status')) {
                $query->where('p.status', $request->status);
            }

            if ($request->filled('search')) {
                $search = $request->search;

                $query->where(function ($q) use ($search) {
                    $q->where('k.nama_kegiatan', 'like', "%{$search}%")
                        ->orWhere('k.lokasi', 'like', "%{$search}%")
                        ->orWhere('t.nama_tim', 'like', "%{$search}%")
                        ->orWhere('penerima.name', 'like', "%{$search}%");
                });
            }

            $data = $query
                ->orderBy('p.created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'message' => 'Daftar penugasan berhasil diambil.',
                'data' => $data
            ], 200);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat mengambil data penugasan.'
            ], 500);
        }
    }

    /**
     * ======================================================
     * DAFTAR PEGAWAI YANG TERSEDIA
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

            $anggotaTim = DB::table('tb_anggota_tim as a')
                ->join('users as u', 'u.id', '=', 'a.pegawai_id')
                ->where('a.tim_id', $kegiatan->tim_id)
                ->select(
                    'u.id',
                    'u.name'
                )
                ->orderBy('u.name')
                ->get();

            $pegawaiTersedia = $anggotaTim->filter(function ($pegawai) use ($kegiatan) {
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
     * DETAIL PENUGASAN
     * ======================================================
     */
    public function show(Request $request, $id)
    {
        try {
            $user = $request->user();

            $penugasan = $this->getDetailPenugasan($id);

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
     * TAMBAH PENUGASAN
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

                $anggota = DB::table('tb_anggota_tim')
                    ->where('tim_id', $kegiatan->tim_id)
                    ->where('pegawai_id', $validated['ditugaskan_kepada'])
                    ->exists();

                if (!$anggota) {
                    throw new \RuntimeException('BUKAN_ANGGOTA_TIM');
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

            // Kirim notifikasi WhatsApp setelah response dikirim ke aplikasi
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
                    'Pegawai yang dipilih bukan anggota tim kegiatan tersebut.',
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
     * UPDATE PENUGASAN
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

            // Simpan ID pegawai lama sebelum di-update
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

                $anggota = DB::table('tb_anggota_tim')
                    ->where('tim_id', $penugasan->tim_id)
                    ->where('pegawai_id', $validated['ditugaskan_kepada'])
                    ->exists();

                if (!$anggota) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pegawai yang dipilih bukan anggota tim kegiatan tersebut.'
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

                // Reset status reminder agar pegawai pengganti tetap mendapat pengingat H-1 hari & H-1 jam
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

            // Kirim notifikasi WhatsApp jika penerima tugas diganti ke pegawai lain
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
     * HAPUS PENUGASAN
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

        // 1. Kirim pesan ke Pegawai sebelumnya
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

        // 2. Kirim pesan ke Pegawai pengganti (yang baru)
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

            // Normalisasi nomor HP (hapus karakter non-angka, ubah awalan 0 menjadi 62)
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
     * ======================================================
     */
    /**
     * ======================================================
     * PEMERIKSAAN BENTROK JADWAL PEGAWAI
     * (Cek ke tb_penugasan DAN tb_kegiatan_petugas / Translok)
     * ======================================================
     */
    private function pegawaiMemilikiBentrok(
        $pegawaiId,
        $kegiatan,
        $excludePenugasanId = null
    ): bool {
        // 1. CEK BENTROK DI TB_PENUGASAN (Kegiatan Reguler)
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

        $bentrokTranslok = DB::table('tb_translok_alokasi')
            ->where('pegawai_id', $pegawaiId)
            ->whereIn('status', ['draft', 'disetujui', 'selesai'])
            ->where('tanggal_mulai', '<=', $kegiatan->tanggal_selesai)
            ->where('tanggal_selesai', '>=', $kegiatan->tanggal_mulai)
            ->exists();

        return $bentrokTranslok;
    }

    /**
     * ======================================================
     * DETAIL PENUGASAN DENGAN INFORMASI KEGIATAN DAN TIM
     * ======================================================
     */
    private function getDetailPenugasan($id)
    {
        return DB::table('tb_penugasan as p')
            ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
            ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
            ->join('users as penerima', 'penerima.id', '=', 'p.ditugaskan_kepada')
            ->join('users as pemberi', 'pemberi.id', '=', 'p.ditugaskan_oleh')
            ->where('p.id', $id)
            ->select(
                'p.id',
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

                'k.nama_kegiatan',
                'k.uraian_kegiatan',
                'k.lokasi',
                'k.tanggal_mulai',
                'k.tanggal_selesai',
                'k.volume_jam',
                'k.jam_mulai',
                'k.jam_selesai',
                'k.status as status_kegiatan',

                't.nama_tim',
                't.ketua_id',

                'penerima.name as nama_pegawai',
                'pemberi.name as nama_pemberi_tugas'
            )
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
            return (int) $penugasan->ketua_id === (int) $user->id;
        }

        if ($role === 'pegawai') {
            return (int) $penugasan->ditugaskan_kepada === (int) $user->id;
        }

        return false;
    }
}