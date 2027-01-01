<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Buyer;
use App\Models\BuyerScreening;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * F05 Pemesanan Unit.
 * Jalankan: php artisan test --configuration=phpunit.f05.xml
 * RefreshDatabase mengosongkan database, jadi hanya boleh memakai provesta_testing.
 */
class F05PemesananUnitTest extends TestCase
{
    use RefreshDatabase;

    private Unit $unit;

    protected function setUp(): void
    {
        $database = $_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? getenv('DB_DATABASE');
        if ($database !== 'provesta_testing') {
            throw new RuntimeException('Pengujian dihentikan: DB_DATABASE wajib provesta_testing.');
        }
        parent::setUp();
        if (config('database.connections.'.config('database.default').'.database') !== 'provesta_testing') {
            throw new RuntimeException('Pengujian dihentikan: koneksi aktif bukan provesta_testing.');
        }

        $this->seed();
        $this->unit = Unit::query()->create([
            'code' => 'UJI-F05', 'type' => 'Studio', 'location' => 'Lokasi Uji',
            'sale_price' => '400000000.00', 'status' => 'available',
        ]);
    }

    private function pembeli(string $screening = 'approved'): User
    {
        $user = User::factory()->create();
        $user->assignRole('Pembeli');
        $buyer = Buyer::query()->create([
            'user_id' => $user->id, 'name' => 'Pembeli Uji', 'phone' => '080000000000',
        ]);
        BuyerScreening::query()->create([
            'buyer_id' => $buyer->id, 'screening_date' => now()->toDateString(), 'status' => $screening,
        ]);

        return $user;
    }

    private function accounting(): User
    {
        return User::query()->where('email', 'accounting@provesta.test')->firstOrFail();
    }

    private function pesan(User $user, array $ubah = []): TestResponse
    {
        return $this->actingAs($user)->post('/app/pembeli/pesan', array_merge([
            'unit_id' => $this->unit->id,
            'planned_dp' => '100000000',
            'installment_count' => 12,
            'first_due_date' => now()->addMonth()->toDateString(),
        ], $ubah));
    }

    private function putuskan(User $user, Booking $booking, array $data): TestResponse
    {
        return $this->actingAs($user)->patch("/app/accounting/bookings/{$booking->id}/decision", $data);
    }

    private function bookingUnit(): Booking
    {
        return Booking::query()->where('unit_id', $this->unit->id)->latest('id')->firstOrFail();
    }

    // Kriteria 1: unit yang tersedia dapat dipesan.

    public function test_unit_tersedia_dapat_dipesan_dan_menjadi_reserved(): void
    {
        $this->pesan($this->pembeli())->assertSessionHasNoErrors()->assertRedirect(route('provesta.buyer.index'));

        $this->assertSame('pending', $this->bookingUnit()->status);
        $this->assertSame('400000000.00', $this->bookingUnit()->agreed_price);
        $this->assertSame('reserved', $this->unit->refresh()->status);
    }

    public function test_persetujuan_accounting_membuat_jadwal_yang_totalnya_sama_dengan_harga(): void
    {
        $this->pesan($this->pembeli(), ['installment_count' => 7]);
        $booking = $this->bookingUnit();

        $this->putuskan($this->accounting(), $booking, ['decision' => 'approve'])->assertSessionHasNoErrors();

        $this->assertSame('confirmed', $booking->refresh()->status);
        $this->assertSame(8, $booking->installments()->count()); // 1 DP + 7 cicilan
        $this->assertSame('400000000.00', number_format((float) $booking->installments()->sum('amount'), 2, '.', ''));
    }

    // Kriteria 2: unit yang sudah dipesan tidak dapat dipesan lagi.

    public function test_unit_yang_sudah_diajukan_tidak_dapat_dipesan_pembeli_lain(): void
    {
        $this->pesan($this->pembeli());
        $this->pesan($this->pembeli())->assertSessionHasErrors('unit_id');

        $this->assertSame(1, Booking::query()->where('unit_id', $this->unit->id)->count());
    }

    public function test_unit_terjual_tidak_dapat_dipesan(): void
    {
        $this->unit->update(['status' => 'sold']);
        $this->pesan($this->pembeli())->assertSessionHasErrors('unit_id');

        $this->assertDatabaseMissing('bookings', ['unit_id' => $this->unit->id]);
    }

    // Kriteria 3: pemesanan yang ditolak atau dibatalkan melepaskan unit.

    public function test_pengajuan_ditolak_membuat_unit_tersedia_lagi(): void
    {
        $this->pesan($this->pembeli());
        $booking = $this->bookingUnit();
        $this->putuskan($this->accounting(), $booking, ['decision' => 'reject', 'reason' => 'Data belum sesuai'])
            ->assertSessionHasNoErrors();

        $this->assertSame('rejected', $booking->refresh()->status);
        $this->assertSame('available', $this->unit->refresh()->status);
        $this->pesan($this->pembeli())->assertSessionHasNoErrors();
    }

    public function test_pemesanan_disetujui_lalu_dibatalkan_membuat_unit_tersedia_lagi(): void
    {
        $this->pesan($this->pembeli());
        $booking = $this->bookingUnit();
        $this->putuskan($this->accounting(), $booking, ['decision' => 'approve']);

        $this->actingAs($this->accounting())->patchJson("/bookings/{$booking->id}/cancel")->assertOk();

        $this->assertSame('cancelled', $booking->refresh()->status);
        $this->assertSame('available', $this->unit->refresh()->status);
    }

    public function test_penolakan_tanpa_alasan_tidak_diterima(): void
    {
        $this->pesan($this->pembeli());
        $this->putuskan($this->accounting(), $this->bookingUnit(), ['decision' => 'reject'])
            ->assertSessionHasErrors('reason');

        $this->assertSame('pending', $this->bookingUnit()->status);
    }

    // Aturan bisnis: screening dan DP minimal 25%.

    public function test_pembeli_yang_screeningnya_belum_disetujui_tidak_dapat_memesan(): void
    {
        $this->pesan($this->pembeli('pending'))->assertSessionHasErrors('unit_id');

        $this->assertSame('available', $this->unit->refresh()->status);
    }

    public function test_dp_kurang_dari_25_persen_ditolak(): void
    {
        $this->pesan($this->pembeli(), ['planned_dp' => '99999999.99'])->assertSessionHasErrors('planned_dp');

        $this->assertSame('available', $this->unit->refresh()->status);
    }

    // Hak akses.

    public function test_accounting_tidak_dapat_mengajukan_dan_pembeli_tidak_dapat_menyetujui(): void
    {
        $this->pesan($this->accounting())->assertForbidden();

        $pembeli = $this->pembeli();
        $this->pesan($pembeli);
        $this->putuskan($pembeli, $this->bookingUnit(), ['decision' => 'approve'])->assertForbidden();
        $this->assertSame('pending', $this->bookingUnit()->status);
    }

    public function test_pembeli_tidak_dapat_membuka_pemesanan_orang_lain(): void
    {
        $pemilik = $this->pembeli();
        $this->pesan($pemilik);
        $url = '/bookings/'.$this->bookingUnit()->id;

        $this->actingAs($this->pembeli())->getJson($url)->assertForbidden();
        $this->actingAs($pemilik)->getJson($url)->assertOk();
    }

    // Tenor cicilan paling lama 36 bulan, sama dengan batas saat Accounting menyetujui.

    public function test_tenor_36_bulan_dapat_diajukan_dan_disetujui(): void
    {
        $this->pesan($this->pembeli(), ['installment_count' => 36])->assertSessionHasNoErrors();
        $booking = $this->bookingUnit();
        $this->putuskan($this->accounting(), $booking, ['decision' => 'approve'])->assertSessionHasNoErrors();

        $this->assertSame('confirmed', $booking->refresh()->status);
    }

    public function test_tenor_lebih_dari_36_bulan_ditolak_sejak_formulir(): void
    {
        $this->pesan($this->pembeli(), ['installment_count' => 37])->assertSessionHasErrors('installment_count');

        $this->assertSame('available', $this->unit->refresh()->status);
    }
}
