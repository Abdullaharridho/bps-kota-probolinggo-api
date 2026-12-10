<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UpdateStatusPemesananRuangan extends Command
{
    protected $signature = 'ruangan:update-status';

    protected $description = 'Memperbarui status pemesanan ruangan berdasarkan tanggal dan waktu';

    public function handle(): int
    {
        $sekarang = now();
        $dbName = DB::connection()->getDatabaseName();

        // dipesan -> digunakan
        $jumlahDigunakan = DB::table('tb_pemesanan_ruangan')
            ->where('status', 'dipesan')
            ->whereDate('tanggal', $sekarang->toDateString())
            ->where('waktu_mulai', '<=', $sekarang->format('H:i:s'))
            ->where('waktu_selesai', '>', $sekarang->format('H:i:s'))
            ->update([
                'status' => 'digunakan',
                'updated_at' => $sekarang,
            ]);

        // dipesan/digunakan -> selesai
        $jumlahSelesai = DB::table('tb_pemesanan_ruangan')
            ->whereIn('status', ['dipesan', 'digunakan'])
            ->where(function ($query) use ($sekarang) {
                $query->whereDate('tanggal', '<', $sekarang->toDateString())
                    ->orWhere(function ($q) use ($sekarang) {
                        $q->whereDate('tanggal', $sekarang->toDateString())
                            ->where('waktu_selesai', '<=', $sekarang->format('H:i:s'));
                    });
            })
            ->update([
                'status' => 'selesai',
                'updated_at' => $sekarang,
            ]);

        Log::info('Scheduler ruangan:update-status dijalankan', [
            'db' => $dbName,
            'now' => $sekarang->toDateTimeString(),
            'digunakan_updated' => $jumlahDigunakan,
            'selesai_updated' => $jumlahSelesai,
        ]);

        $this->info('Status pemesanan ruangan berhasil diperbarui.');

        return self::SUCCESS;
    }
}