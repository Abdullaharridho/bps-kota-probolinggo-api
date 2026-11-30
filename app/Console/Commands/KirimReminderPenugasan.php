<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class KirimReminderPenugasan extends Command
{
    protected $signature = 'penugasan:kirim-reminder';
    protected $description = 'Mengirim notifikasi WhatsApp reminder H-1 hari dan H-1 jam untuk penugasan aktif';

    public function handle(): int
    {
        $now = Carbon::now('Asia/Jakarta');

        $this->kirimReminderH1Hari($now);
        $this->kirimReminderH1Jam($now);

        return self::SUCCESS;
    }

    /**
     * Reminder H-1 Hari:
     * Mengirim pesan untuk penugasan berstatus 'proses' yang tanggal_mulai-nya besok.
     */
    private function kirimReminderH1Hari(Carbon $now): void
    {
        // Mulai dikirim setelah pukul 07:00 pagi agar tidak mengganggu jam istirahat dini hari
        if ($now->hour < 7) {
            return;
        }

        $besok = $now->copy()->addDay()->toDateString();

        $daftarPenugasan = DB::table('tb_penugasan as p')
            ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
            ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
            ->join('users as u', 'u.id', '=', 'p.ditugaskan_kepada')
            ->where('p.status', 'proses')
            ->whereNull('p.reminded_h1_day_at')
            ->whereDate('k.tanggal_mulai', $besok)
            ->select(
                'p.id as penugasan_id',
                'p.catatan_penugasan',
                'k.nama_kegiatan',
                'k.lokasi',
                'k.tanggal_mulai',
                'k.tanggal_selesai',
                'k.volume_jam',
                'k.jam_mulai',
                'k.jam_selesai',
                't.nama_tim',
                'u.name as nama_pegawai',
                'u.no_hp'
            )
            ->get();

        foreach ($daftarPenugasan as $item) {
            if (empty($item->no_hp)) {
                continue;
            }

            $waktu   = $this->formatWaktu($item);
            $catatan = !empty($item->catatan_penugasan) ? $item->catatan_penugasan : '-';

            $pesan = "*PENGINGAT PENUGASAN (H-1 HARI)*\n\n"
                . "Halo *{$item->nama_pegawai}*,\n"
                . "Mengingatkan bahwa besok Anda memiliki jadwal penugasan kegiatan:\n\n"
                . "• *Kegiatan:* {$item->nama_kegiatan}\n"
                . "• *Tim:* {$item->nama_tim}\n"
                . "• *Lokasi:* {$item->lokasi}\n"
                . "• *Tanggal:* {$item->tanggal_mulai} s/d {$item->tanggal_selesai}\n"
                . "• *Waktu/Volume:* {$waktu}\n"
                . "• *Catatan:* {$catatan}\n\n"
                . "Mohon dipersiapkan dengan baik.";

            if ($this->sendWhatsApp($item->no_hp, $pesan)) {
                DB::table('tb_penugasan')
                    ->where('id', $item->penugasan_id)
                    ->update(['reminded_h1_day_at' => now()]);
            }
        }
    }

    /**
     * Reminder H-1 Jam:
     * Mengirim pesan untuk penugasan hari ini yang memiliki jam_mulai,
     * dan waktu mulainya berada dalam rentang 1 s/d 65 menit ke depan.
     */
    private function kirimReminderH1Jam(Carbon $now): void
    {
        $hariIni = $now->toDateString();

        $daftarPenugasan = DB::table('tb_penugasan as p')
            ->join('tb_kegiatan as k', 'k.id', '=', 'p.kegiatan_id')
            ->join('tb_tim as t', 't.id', '=', 'k.tim_id')
            ->join('users as u', 'u.id', '=', 'p.ditugaskan_kepada')
            ->where('p.status', 'proses')
            ->whereNull('p.reminded_h1_hour_at')
            ->whereDate('k.tanggal_mulai', $hariIni)
            ->whereNotNull('k.jam_mulai')
            ->select(
                'p.id as penugasan_id',
                'p.catatan_penugasan',
                'k.nama_kegiatan',
                'k.lokasi',
                'k.tanggal_mulai',
                'k.tanggal_selesai',
                'k.volume_jam',
                'k.jam_mulai',
                'k.jam_selesai',
                't.nama_tim',
                'u.name as nama_pegawai',
                'u.no_hp'
            )
            ->get();

        foreach ($daftarPenugasan as $item) {
            if (empty($item->no_hp)) {
                continue;
            }

            // Gabungkan tanggal_mulai + jam_mulai menjadi timestamp lengkap
            $waktuMulai = Carbon::parse("{$item->tanggal_mulai} {$item->jam_mulai}", 'Asia/Jakarta');
            $selisihMenit = $now->diffInMinutes($waktuMulai, false);

            // Kirim jika waktu mulai tinggal 1 sampai 65 menit lagi
            if ($selisihMenit > 0 && $selisihMenit <= 65) {
                $waktu   = $this->formatWaktu($item);
                $catatan = !empty($item->catatan_penugasan) ? $item->catatan_penugasan : '-';

                $pesan = "*PENGINGAT PENUGASAN (1 JAM LAGI)*\n\n"
                    . "Halo *{$item->nama_pegawai}*,\n"
                    . "Kegiatan Anda akan segera dimulai dalam waktu kurang dari 1 jam:\n\n"
                    . "• *Kegiatan:* {$item->nama_kegiatan}\n"
                    . "• *Tim:* {$item->nama_tim}\n"
                    . "• *Lokasi:* {$item->lokasi}\n"
                    . "• *Waktu:* {$waktu}\n"
                    . "• *Catatan:* {$catatan}\n\n"
                    . "Jangan lupa mengisi laporan & dokumentasi setelah kegiatan selesai.";

                if ($this->sendWhatsApp($item->no_hp, $pesan)) {
                    DB::table('tb_penugasan')
                        ->where('id', $item->penugasan_id)
                        ->update(['reminded_h1_hour_at' => now()]);
                }
            }
        }
    }

    private function formatWaktu($item): string
    {
        if (!empty($item->jam_mulai) && !empty($item->jam_selesai)) {
            return "{$item->jam_mulai} - {$item->jam_selesai} WIB ({$item->volume_jam} Jam)";
        }

        return "{$item->volume_jam} Jam";
    }

    private function sendWhatsApp(string $target, string $message): bool
    {
        try {
            $token = env('FONNTE_API_KEY');
            $url   = env('FONNTE_API_URL', 'https://api.fonnte.com/send');

            if (empty($token) || empty($url)) {
                return false;
            }

            $nomor = preg_replace('/[^0-9]/', '', $target);
            if (str_starts_with($nomor, '0')) {
                $nomor = '62' . substr($nomor, 1);
            }

            $response = Http::withHeaders([
                'Authorization' => $token,
            ])->timeout(10)->post($url, [
                'target'  => $nomor,
                'message' => $message,
            ]);

            return $response->successful();
        } catch (Throwable $e) {
            report($e);
            return false;
        }
    }
}