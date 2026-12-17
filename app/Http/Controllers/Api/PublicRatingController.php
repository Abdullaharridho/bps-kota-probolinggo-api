<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PublicRatingController extends Controller
{
    public function index(Request $request)
    {
        $perPage = (int) $request->query('per_page', 20);
        $rating = $request->query('rating');

        $query = DB::table('public_ratings')
            ->orderByDesc('created_at');

        if (!empty($rating)) {
            $query->where('rating', (int) $rating);
        }

        $data = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Daftar rating publik berhasil diambil.',
            'data' => $data->items(),
            'meta' => [
                'current_page' => $data->currentPage(),
                'last_page' => $data->lastPage(),
                'per_page' => $data->perPage(),
                'total' => $data->total(),
            ],
        ]);
    }
    /**
     * Cek apakah perangkat (anonymous_id) harus diminta rating.
     * GET /api/public-rating/check?anonymous_id=xxx
     */
    public function check(Request $request)
    {
        $anonymousId = trim((string) $request->query('anonymous_id'));

        if ($anonymousId === '') {
            return response()->json([
                'success' => false,
                'should_show' => false,
                'has_rated' => false,
                'message' => 'anonymous_id wajib diisi.',
            ], 422);
        }

        // 1. Jika sudah pernah rating, selamanya tidak ditampilkan lagi
        $sudahRating = DB::table('public_ratings')
            ->where('anonymous_id', $anonymousId)
            ->exists();

        if ($sudahRating) {
            return response()->json([
                'success' => true,
                'should_show' => false,
                'has_rated' => true,
                'kunjungan' => 0,
            ]);
        }

        // 2. Hitung kunjungan dari tabel activity_logs (kelipatan 5)
        $jumlahKunjungan = DB::table('activity_logs')
            ->where('anonymous_id', $anonymousId)
            ->where('event', 'app_open') // sesuaikan dengan nama event buka aplikasi Anda
            ->count();

        $shouldShow = $jumlahKunjungan > 0 && ($jumlahKunjungan % 5 === 0);

        return response()->json([
            'success' => true,
            'should_show' => $shouldShow,
            'has_rated' => false,
            'kunjungan' => $jumlahKunjungan,
        ]);
    }

    /**
     * Simpan rating publik (1 perangkat = 1 kali).
     * POST /api/public-rating
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'anonymous_id' => 'required|string|max:100',
            'rating' => 'required|integer|min:1|max:5',
            'saran' => 'nullable|string|max:500',
        ]);

        $now = now();

        $exists = DB::table('public_ratings')
            ->where('anonymous_id', $validated['anonymous_id'])
            ->exists();

        if ($exists) {
            DB::table('public_ratings')
                ->where('anonymous_id', $validated['anonymous_id'])
                ->update([
                    'rating' => $validated['rating'],
                    'saran' => $validated['saran'] ?? null,
                    'updated_at' => $now,
                ]);
        } else {
            DB::table('public_ratings')->insert([
                'anonymous_id' => $validated['anonymous_id'],
                'rating' => $validated['rating'],
                'saran' => $validated['saran'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $data = DB::table('public_ratings')
            ->where('anonymous_id', $validated['anonymous_id'])
            ->first();

        return response()->json([
            'success' => true,
            'message' => 'Terima kasih atas penilaian Anda.',
            'data' => $data,
        ], 201);
    }

    /**
     * Rekap rating untuk kebutuhan dashboard internal / pimpinan.
     * GET /api/public-rating/summary
     */
    public function summary()
    {
        $total = DB::table('public_ratings')->count();
        $rataRata = $total > 0
            ? round((float) DB::table('public_ratings')->avg('rating'), 2)
            : 0;

        $perBintang = DB::table('public_ratings')
            ->select('rating', DB::raw('COUNT(*) as jumlah'))
            ->groupBy('rating')
            ->pluck('jumlah', 'rating');

        return response()->json([
            'success' => true,
            'data' => [
                'total_responden' => $total,
                'rata_rata' => $rataRata,
                'distribusi' => [
                    '5' => (int) ($perBintang[5] ?? 0),
                    '4' => (int) ($perBintang[4] ?? 0),
                    '3' => (int) ($perBintang[3] ?? 0),
                    '2' => (int) ($perBintang[2] ?? 0),
                    '1' => (int) ($perBintang[1] ?? 0),
                ],
            ],
        ]);
    }
}