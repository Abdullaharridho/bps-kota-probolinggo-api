<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ActivityLogController extends Controller
{
    /**
     * Mencatat aktivitas pengguna anonim.
     * Endpoint ini bersifat PUBLIC.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'anonymous_id' => [
                'required',
                'string',
                'max:100',
            ],
            'event' => [
                'required',
                'string',
                'max:50',
                Rule::in([
                    'app_open',
                    'screen_view',
                    'app_close',
                ]),
            ],
            'screen' => [
                'nullable',
                'string',
                'max:100',
            ],
            'device_model' => [
                'nullable',
                'string',
                'max:255',
            ],
            'android_version' => [
                'nullable',
                'integer',
                'min:21',
                'max:100',
            ],
            'metadata' => [
                'nullable',
                'array',
            ],
        ]);

        $activityLog = ActivityLog::create([
            'anonymous_id' => $validated['anonymous_id'],
            'event' => $validated['event'],
            'screen' => $validated['screen'] ?? null,
            'device_model' => $validated['device_model'] ?? null,
            'android_version' => $validated['android_version'] ?? null,
            'metadata' => $validated['metadata'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Aktivitas berhasil dicatat.',
            'data' => [
                'id' => $activityLog->id,
            ],
        ], 201);
    }

    /**
     * Menghitung jumlah pengguna yang sedang aktif saat ini (realtime).
     * Pengguna dianggap aktif jika log terakhirnya bukan 'app_close'
     * dalam rentang $timeoutMinutes terakhir.
     */
    private function getActiveUsersCount(int $timeoutMinutes = 15): int
    {
        $latestLogIds = ActivityLog::query()
            ->select(DB::raw('MAX(id) as id'))
            ->where('created_at', '>=', now()->subMinutes($timeoutMinutes))
            ->groupBy('anonymous_id');

        return ActivityLog::query()
            ->whereIn('id', $latestLogIds)
            ->where('event', '!=', 'app_close')
            ->count();
    }

    /**
     * Statistik penggunaan aplikasi untuk pengguna PUBLIC.
     */
    public function statistics(Request $request)
    {
        $validated = $request->validate([
            'start_date' => [
                'nullable',
                'date',
            ],
            'end_date' => [
                'nullable',
                'date',
                'after_or_equal:start_date',
            ],
        ]);

        $startDate = $validated['start_date']
            ?? now()->startOfMonth()->toDateString();

        $endDate = $validated['end_date']
            ?? now()->toDateString();

        $query = ActivityLog::query()
            ->whereBetween('created_at', [
                $startDate . ' 00:00:00',
                $endDate . ' 23:59:59',
            ]);

        $uniqueUsers = (clone $query)
            ->distinct('anonymous_id')
            ->count('anonymous_id');

        $totalAccess = (clone $query)
            ->count();

        $activeUsers = $this->getActiveUsersCount(15);

        $screenStatistics = (clone $query)
            ->whereNotNull('screen')
            ->select(
                'screen',
                DB::raw('COUNT(*) as total')
            )
            ->groupBy('screen')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        return response()->json([
            'success' => true,
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'active_users' => $activeUsers,
                'users_accessing' => $uniqueUsers,
                'total_access' => $totalAccess,
            ],
            'popular_screens' => $screenStatistics,
        ]);
    }

    /**
     * Statistik penggunaan aplikasi untuk SUPER ADMIN.
     */
    public function adminStatistics(Request $request)
    {
        $validated = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $startDate = $validated['start_date']
            ?? now()->startOfMonth()->toDateString();

        $endDate = $validated['end_date']
            ?? now()->toDateString();

        $query = ActivityLog::query()
            ->whereBetween('created_at', [
                $startDate . ' 00:00:00',
                $endDate . ' 23:59:59',
            ]);

        $uniqueUsers = (clone $query)
            ->distinct('anonymous_id')
            ->count('anonymous_id');

        $totalAccess = (clone $query)
            ->count();

        $activeUsers = $this->getActiveUsersCount(15);

        $activitySessions = (clone $query)
            ->whereIn('event', [
                'app_open',
                'app_close',
            ])
            ->select([
                'anonymous_id',
                'event',
                'created_at',
            ])
            ->orderBy('anonymous_id')
            ->orderBy('created_at')
            ->get();

        $totalDurationSeconds = 0;
        $openSessions = [];

        foreach ($activitySessions as $activity) {
            $anonymousId = $activity->anonymous_id;

            if ($activity->event === 'app_open') {
                $openSessions[$anonymousId] = $activity->created_at;
                continue;
            }

            if (
                $activity->event === 'app_close' &&
                isset($openSessions[$anonymousId])
            ) {
                $openTime = $openSessions[$anonymousId];
                $closeTime = $activity->created_at;
                $duration = $openTime->diffInSeconds($closeTime);

                if ($duration > 0) {
                    $totalDurationSeconds += $duration;
                }

                unset($openSessions[$anonymousId]);
            }
        }

        $eventStatistics = (clone $query)
            ->select(
                'event',
                DB::raw('COUNT(*) as total')
            )
            ->groupBy('event')
            ->orderByDesc('total')
            ->get();

        $screenStatistics = (clone $query)
            ->whereNotNull('screen')
            ->select(
                'screen',
                DB::raw('COUNT(*) as total')
            )
            ->groupBy('screen')
            ->orderByDesc('total')
            ->get();

        $deviceStatistics = (clone $query)
            ->whereNotNull('device_model')
            ->select(
                'device_model',
                DB::raw('COUNT(DISTINCT anonymous_id) as total_users')
            )
            ->groupBy('device_model')
            ->orderByDesc('total_users')
            ->get();

        $androidStatistics = (clone $query)
            ->whereNotNull('android_version')
            ->select(
                'android_version',
                DB::raw('COUNT(DISTINCT anonymous_id) as total_users')
            )
            ->groupBy('android_version')
            ->orderByDesc('total_users')
            ->get();

        return response()->json([
            'success' => true,
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'active_users' => $activeUsers,
                'users_accessing' => $uniqueUsers,
                'total_access' => $totalAccess,
                'total_duration_seconds' => $totalDurationSeconds,
            ],
            'events' => $eventStatistics,
            'screens' => $screenStatistics,
            'devices' => $deviceStatistics,
            'android_versions' => $androidStatistics,
        ]);
    }
}