<?php

namespace App\Console\Commands;

use App\Models\ResignationRequest;
use Carbon\Carbon;
use Illuminate\Console\Command;

class DeactivateDueResignations extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'resignations:deactivate-due {date?}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Nonaktifkan otomatis akun pegawai yang pengunduran dirinya sudah disetujui dan memasuki tanggal efektif berhenti';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dateArg = $this->argument('date');
        $asOfDate = $dateArg
            ? Carbon::parse($dateArg, 'Asia/Jakarta')->startOfDay()
            : Carbon::today('Asia/Jakarta');

        $count = ResignationRequest::deactivateDueResignations(null, $asOfDate);

        $this->info("Selesai. {$count} akun pegawai resign berhasil dinonaktifkan otomatis.");

        return self::SUCCESS;
    }
}
