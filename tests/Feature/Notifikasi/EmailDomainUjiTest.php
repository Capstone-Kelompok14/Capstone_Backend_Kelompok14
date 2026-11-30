<?php

use App\Enums\KanalNotifikasi;
use App\Enums\Role;
use App\Enums\StatusPengiriman;
use App\Enums\StatusReq;
use App\Jobs\KirimEmailNotifikasi;
use App\Mail\NotifikasiMail;
use App\Models\JobRequirement;
use App\Models\Notifikasi;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Services\NotifikasiService;
use App\Support\AlamatEmail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/** Email yang benar-benar diterima transport `array` (melewati listener MessageSending). */
function emailTerkirim(): array
{
    return collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
        ->flatMap(fn ($m) => collect($m->getEnvelope()->getRecipients())->map->getAddress())
        ->all();
}

describe('AlamatEmail::bisaDikirim', function () {
    it('menolak TLD cadangan RFC 2606 dan menerima domain biasa', function (string $email, bool $boleh) {
        expect(AlamatEmail::bisaDikirim($email))->toBe($boleh);
    })->with([
        ['talent@intellisys.test', false],
        ['HR@Intellisys.TEST', false],
        ['a@contoh.example', false],
        ['a@x.invalid', false],
        ['a@localhost', false],
        ['a@app.localhost.', false],
        ['', false],
        ['randy@gmail.com', true],
        ['a@example.com', true],
        ['a@testing.co.id', true],
        ['a@intellisys.test.id', true],
    ]);
});

describe('Notifikasi kanal email ke domain uji', function () {
    it('penerima @intellisys.test: tidak ada job email, notifikasi tetap tampil di lonceng', function () {
        Queue::fake();
        $user = User::factory()->create(['email' => 'talent@intellisys.test', 'role' => Role::Talent]);

        $notifikasi = app(NotifikasiService::class)->kirim($user, 'uji', 'Pesan uji.', KanalNotifikasi::Email);

        Queue::assertNotPushed(KirimEmailNotifikasi::class);
        expect($notifikasi->fresh())
            ->kanal->toBe(KanalNotifikasi::Sistem)
            ->status_pengiriman->toBe(StatusPengiriman::Terkirim);

        $this->actingAs($user)->getJson('/api/v1/notifikasi')
            ->assertOk()
            ->assertJsonPath('data.0.pesan', 'Pesan uji.');
    });

    it('penerima gmail: job email tetap dikirim', function () {
        Queue::fake();
        $user = User::factory()->create(['email' => 'randy@gmail.com']);

        $notifikasi = app(NotifikasiService::class)->kirim($user, 'uji', 'Pesan uji.', KanalNotifikasi::Email);

        Queue::assertPushed(KirimEmailNotifikasi::class, fn ($job) => $job->notifikasi->is($notifikasi));
        expect($notifikasi->fresh()->kanal)->toBe(KanalNotifikasi::Email);
    });

    it('job yang telanjur di antrean tidak mengirim ke domain uji, tetapi mengirim ke gmail', function () {
        Mail::fake();
        $uji = Notifikasi::factory()->create([
            'kanal' => KanalNotifikasi::Email,
            'id_user_penerima' => User::factory()->create(['email' => 'hr@intellisys.test'])->id_user,
        ]);
        $gmail = Notifikasi::factory()->create([
            'kanal' => KanalNotifikasi::Email,
            'id_user_penerima' => User::factory()->create(['email' => 'hr.klien@gmail.com'])->id_user,
        ]);

        (new KirimEmailNotifikasi($uji))->handle();
        (new KirimEmailNotifikasi($gmail))->handle();

        Mail::assertSent(NotifikasiMail::class, 1);
        Mail::assertSent(NotifikasiMail::class, fn ($m) => $m->hasTo('hr.klien@gmail.com'));
        expect($uji->fresh())->kanal->toBe(KanalNotifikasi::Sistem)->status_pengiriman->toBe(StatusPengiriman::Terkirim)
            ->and($gmail->fresh()->status_pengiriman)->toBe(StatusPengiriman::Terkirim);
    });

    it('pengingat harian (cron 07.00): akun @intellisys.test tidak memicu email, akun gmail tetap', function () {
        Queue::fake();
        $managerUji = User::factory()->create(['email' => 'manager@intellisys.test', 'role' => Role::Manager]);
        $managerGmail = User::factory()->create(['email' => 'manager.asli@gmail.com', 'role' => Role::Manager]);
        $job = JobRequirement::factory()->create(['status_req' => StatusReq::Diproses, 'sla_deadline' => now()->subDay()]);
        $job->accountManager->user->update(['email' => 'am@intellisys.test']);

        $this->artisan('notifikasi:pengingat')->assertSuccessful();

        $sla = fn (User $u) => Notifikasi::where('id_user_penerima', $u->id_user)->where('tipe_notifikasi', 'sla_terlambat')->first();
        expect($sla($managerUji)->kanal)->toBe(KanalNotifikasi::Sistem)
            ->and($sla($job->accountManager->user)->kanal)->toBe(KanalNotifikasi::Sistem)
            ->and($sla($managerGmail)->kanal)->toBe(KanalNotifikasi::Email);
        Queue::assertPushed(KirimEmailNotifikasi::class, 1);
        Queue::assertPushed(KirimEmailNotifikasi::class, fn ($job) => $job->notifikasi->id_user_penerima === $managerGmail->id_user);
    });
});

describe('Reset password ke domain uji', function () {
    it('@intellisys.test tidak dikirimi email reset, respons tetap sama', function () {
        Notification::fake();
        $uji = User::factory()->create(['email' => 'talent@intellisys.test']);

        $this->postJson('/api/v1/auth/lupa-password', ['email' => 'talent@intellisys.test'])
            ->assertOk()
            ->assertJsonPath('message', 'Jika email terdaftar, tautan reset sudah dikirim. Jika tidak ada di Kotak Masuk, cek folder Spam.');

        Notification::assertNotSentTo($uji, ResetPasswordNotification::class);
    });

    it('gmail tetap dikirimi email reset', function () {
        Notification::fake();
        $gmail = User::factory()->create(['email' => 'randy@gmail.com']);

        $this->postJson('/api/v1/auth/lupa-password', ['email' => 'randy@gmail.com'])->assertOk();

        Notification::assertSentTo($gmail, ResetPasswordNotification::class, fn ($n, array $channels) => $channels === ['mail']);
    });
});

describe('Jaring pengaman semua jalur email (MessageSending)', function () {
    it('email langsung ke domain uji dibatalkan, ke gmail terkirim, penerima campuran disaring', function () {
        config(['mail.default' => 'array']);

        Mail::raw('isi', fn ($m) => $m->to('ts@intellisys.test')->subject('uji'));
        expect(emailTerkirim())->toBe([]);

        Mail::raw('isi', fn ($m) => $m->to('randy@gmail.com')->subject('uji'));
        expect(emailTerkirim())->toBe(['randy@gmail.com']);

        Mail::raw('isi', fn ($m) => $m->to('a@intellisys.test')->cc('b@gmail.com')->bcc('c@contoh.invalid')->subject('uji'));
        expect(emailTerkirim())->toBe(['randy@gmail.com', 'b@gmail.com']);
    });

    it('notifikasi reset password lewat mailer asli tidak sampai ke transport untuk domain uji', function () {
        config(['mail.default' => 'array']);
        $uji = User::factory()->create(['email' => 'hr@intellisys.test']);
        $gmail = User::factory()->create(['email' => 'hr.klien@gmail.com']);

        $uji->notify(new ResetPasswordNotification('token'));
        $gmail->notify(new ResetPasswordNotification('token'));

        expect(emailTerkirim())->toBe(['hr.klien@gmail.com']);
    });
});
