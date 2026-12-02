<?php

use App\Models\ApprovalStep;
use App\Models\ApprovalWorkflow;
use App\Models\Feature;
use App\Models\Notification;
use App\Models\Shift;
use App\Models\ShiftSchedule;
use App\Models\ShiftSwap;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Roster;
use Database\Seeders\AvanaDemoSeeder;

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);

    $this->tokenFor = function (string $email): string {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/login', [
            'device_id' => 'pest-'.$email,
            'email' => $email,
            'password' => 'password',
        ])->json('access_token');
    };

    // Several people act in one test. Logging in leaves the JWT singleton
    // holding the newest token, which it would prefer over the header.
    $this->as = function (string $token) {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');

        return $this->withHeader('Authorization', 'Bearer '.$token);
    };

    $this->requester = User::where('email', 'bagus.p@nusantara.co.id')->firstOrFail()->employee;
    $this->partner = User::where('email', 'siti.n@nusantara.co.id')->firstOrFail()->employee;
    $this->manager = User::where('email', 'maya.s@nusantara.co.id')->firstOrFail()->employee;
    $this->requester->update(['manager_id' => $this->manager->id, 'is_top_approver' => false]);

    $tenantId = (int) $this->requester->tenant_id;

    $this->pagi = Shift::create([
        'tenant_id' => $tenantId, 'code' => 'PG-FLOW', 'name' => 'Pagi',
        'start_time' => '08:00:00', 'end_time' => '16:00:00',
        'late_tolerance_minutes' => 5, 'status' => 'active',
    ]);
    $this->malam = Shift::create([
        'tenant_id' => $tenantId, 'code' => 'ML-FLOW', 'name' => 'Malam',
        'start_time' => '22:00:00', 'end_time' => '06:00:00',
        'late_tolerance_minutes' => 5, 'status' => 'active',
    ]);

    $this->date = now()->addDays(2)->toDateString();

    foreach ([[$this->requester, $this->pagi], [$this->partner, $this->malam]] as [$employee, $shift]) {
        ShiftSchedule::create([
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'date' => $this->date,
        ]);
    }

    $this->requesterToken = ($this->tokenFor)('bagus.p@nusantara.co.id');
    $this->partnerToken = ($this->tokenFor)('siti.n@nusantara.co.id');
    $this->managerToken = ($this->tokenFor)('maya.s@nusantara.co.id');

    $this->submit = function (): ShiftSwap {
        ($this->as)($this->requesterToken)
            ->postJson('/api/v1/me/shift-swaps', [
                'target_id' => $this->partner->id,
                'date' => $this->date,
                'reason' => 'Ada acara keluarga',
            ])
            ->assertCreated();

        return ShiftSwap::latest('id')->firstOrFail();
    };
});

it('waits for the colleague before anyone approves it', function (): void {
    $swap = ($this->submit)();

    expect($swap->status)->toBe(ShiftSwap::STATUS_AWAITING_PARTNER);
    expect((int) $swap->employee_id)->toBe($this->requester->id);
    expect($swap->current_approver_id)->toBeNull();

    // The colleague is asked…
    expect(Notification::where('user_id', $this->partner->user_id)->where('title', 'Permintaan Tukar Shift')->exists())->toBeTrue();

    // …and the manager has nothing to approve yet.
    ($this->as)($this->managerToken)
        ->getJson('/api/v1/mss/approvals')
        ->assertOk()
        ->assertJsonMissing(['type' => 'tukar_shift']);

    ($this->as)($this->partnerToken)
        ->getJson('/api/v1/me/shift-swaps')
        ->assertOk()
        ->assertJsonPath('data.0.direction', 'incoming')
        ->assertJsonPath('data.0.can_respond', true)
        ->assertJsonPath('data.0.status_label', 'Menunggu Rekan');
});

it('routes an accepted swap to the requester manager and swaps the roster on approval', function (): void {
    $swap = ($this->submit)();

    ($this->as)($this->partnerToken)
        ->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")
        ->assertOk();

    $swap->refresh();
    expect($swap->status)->toBe(ShiftSwap::STATUS_PENDING);
    expect((int) $swap->current_approver_id)->toBe($this->manager->id);
    expect($swap->partner_responded_at)->not->toBeNull();
    expect(Notification::where('user_id', $this->manager->user_id)->where('title', 'Persetujuan Tukar Shift')->exists())->toBeTrue();

    ($this->as)($this->managerToken)
        ->getJson('/api/v1/mss/approvals')
        ->assertOk()
        ->assertJsonFragment(['id' => "tukar_shift-{$swap->id}", 'type_label' => 'Tukar Shift']);

    ($this->as)($this->managerToken)
        ->postJson("/api/v1/mss/approvals/tukar_shift-{$swap->id}/act", ['action' => 'approve'])
        ->assertOk();

    expect($swap->fresh()->status)->toBe(ShiftSwap::STATUS_APPROVED);

    $tenantId = (int) $swap->tenant_id;
    expect((int) Roster::scheduleFor($tenantId, $this->requester->id, $this->date)->shift_id)->toBe($this->malam->id);
    expect((int) Roster::scheduleFor($tenantId, $this->partner->id, $this->date)->shift_id)->toBe($this->pagi->id);

    // The decision stays in the manager's MSS history.
    ($this->as)($this->managerToken)
        ->getJson('/api/v1/mss/history')
        ->assertOk()
        ->assertJsonFragment(['id' => "tukar_shift-{$swap->id}", 'status' => 'approved']);

    // The requester hears the outcome.
    expect(Notification::where('user_id', $this->requester->user_id)->where('title', 'Tukar Shift disetujui')->exists())->toBeTrue();
});

it('keeps both rosters when the manager rejects', function (): void {
    $swap = ($this->submit)();
    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertOk();

    ($this->as)($this->managerToken)
        ->postJson("/api/v1/mss/approvals/tukar_shift-{$swap->id}/act", ['action' => 'reject', 'reason' => 'Kurang orang'])
        ->assertOk();

    $swap->refresh();
    expect($swap->status)->toBe(ShiftSwap::STATUS_REJECTED);
    expect($swap->rejection_reason)->toBe('Kurang orang');
    expect((int) Roster::scheduleFor((int) $swap->tenant_id, $this->requester->id, $this->date)->shift_id)->toBe($this->pagi->id);
});

it('follows the tenant Tukar Shift workflow when one exists', function (): void {
    $approver = User::where('email', 'rizki.m@nusantara.co.id')->firstOrFail()->employee;

    $workflow = ApprovalWorkflow::create([
        'tenant_id' => $this->requester->tenant_id,
        'name' => 'Tukar Shift via Ops',
        'request_type' => 'shift_swap',
        'approval_mode' => 'sequential',
        'is_active' => true,
    ]);
    ApprovalStep::create([
        'tenant_id' => $this->requester->tenant_id,
        'approval_workflow_id' => $workflow->id,
        'step_order' => 1,
        'approver_type' => 'specific_user',
        'approver_user_id' => $approver->id,
    ]);

    $swap = ($this->submit)();
    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertOk();

    expect((int) $swap->fresh()->current_approver_id)->toBe($approver->id);

    $approverToken = ($this->tokenFor)('rizki.m@nusantara.co.id');

    ($this->as)($approverToken)
        ->postJson("/api/v1/mss/approvals/tukar_shift-{$swap->id}/act", ['action' => 'approve'])
        ->assertOk();

    expect($swap->fresh()->status)->toBe(ShiftSwap::STATUS_APPROVED);
    expect((int) Roster::scheduleFor((int) $swap->tenant_id, $this->requester->id, $this->date)->shift_id)->toBe($this->malam->id);
});

it('approves on the spot when the requester is a top approver', function (): void {
    $this->requester->update(['is_top_approver' => true]);

    $swap = ($this->submit)();
    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertOk();

    expect($swap->fresh()->status)->toBe(ShiftSwap::STATUS_APPROVED);
    expect((int) Roster::scheduleFor((int) $swap->tenant_id, $this->partner->id, $this->date)->shift_id)->toBe($this->pagi->id);
});

it('ends the swap when the colleague declines', function (): void {
    $swap = ($this->submit)();

    ($this->as)($this->partnerToken)
        ->postJson("/api/v1/me/shift-swaps/{$swap->id}/decline", ['reason' => 'Sudah ada acara'])
        ->assertOk();

    $swap->refresh();
    expect($swap->status)->toBe(ShiftSwap::STATUS_DECLINED);
    expect($swap->rejection_reason)->toBe('Sudah ada acara');
    expect(Notification::where('user_id', $this->requester->user_id)->where('title', 'Tukar Shift ditolak rekan')->exists())->toBeTrue();

    ($this->as)($this->managerToken)
        ->getJson('/api/v1/mss/approvals')
        ->assertJsonMissing(['type' => 'tukar_shift']);
});

it('lets only the named colleague answer, and only once', function (): void {
    $swap = ($this->submit)();

    ($this->as)($this->requesterToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertNotFound();
    ($this->as)($this->managerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertNotFound();

    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertOk();
    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/decline")->assertStatus(422);
});

it('lets the requester cancel an open swap but not a decided one', function (): void {
    $swap = ($this->submit)();
    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertOk();

    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/cancel")->assertNotFound();

    ($this->as)($this->requesterToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/cancel")->assertOk();
    expect($swap->fresh()->status)->toBe(ShiftSwap::STATUS_CANCELLED);

    // Gone from the manager's queue with it.
    ($this->as)($this->managerToken)
        ->getJson('/api/v1/mss/approvals')
        ->assertJsonMissing(['type' => 'tukar_shift']);

    ($this->as)($this->requesterToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/cancel")->assertStatus(422);
});

it('previews what the two would trade on a date', function (): void {
    ($this->as)($this->requesterToken)
        ->getJson('/api/v1/me/shift-swaps/preview?target_id='.$this->partner->id.'&date='.$this->date)
        ->assertOk()
        ->assertJsonPath('data.mine.shift', 'Pagi')
        ->assertJsonPath('data.theirs.shift', 'Malam')
        ->assertJsonPath('data.theirs.start', '22:00')
        ->assertJsonPath('data.can_swap', true);

    $empty = now()->addDays(9)->toDateString();

    ($this->as)($this->requesterToken)
        ->getJson('/api/v1/me/shift-swaps/preview?target_id='.$this->partner->id.'&date='.$empty)
        ->assertOk()
        ->assertJsonPath('data.mine', null)
        ->assertJsonPath('data.can_swap', false);
});

it('closes the API when the tenant switches Tukar Shift off', function (): void {
    Tenant::findOrFail($this->requester->tenant_id)->features()->updateOrCreate(
        ['feature_id' => Feature::where('code', 'shift_swap')->value('id')],
        ['is_enabled' => false],
    );

    ($this->as)($this->requesterToken)->getJson('/api/v1/me/shift-swaps')->assertForbidden();
    ($this->as)($this->requesterToken)
        ->postJson('/api/v1/me/shift-swaps', ['target_id' => $this->partner->id, 'date' => $this->date])
        ->assertForbidden();
});

it('shows an accepted swap in the web approval centre and swaps the roster from there', function (): void {
    $swap = ($this->submit)();
    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertOk();

    $this->app['auth']->forgetGuards();
    $hr = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();

    $this->actingAs($hr)
        ->get('/avana/approval?jenis=tukar_shift')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('counts.tukar_shift', 1)
            ->where('pending.0.type', 'tukar_shift'));

    $this->actingAs($hr)
        ->post("/avana/approval/tukar_shift/{$swap->id}/approve")
        ->assertRedirect();

    expect($swap->fresh()->status)->toBe(ShiftSwap::STATUS_APPROVED);
    expect((int) Roster::scheduleFor((int) $swap->tenant_id, $this->requester->id, $this->date)->shift_id)->toBe($this->malam->id);
});

it('will not let the web screen approve a swap the colleague has not agreed to', function (): void {
    $swap = ($this->submit)();

    $this->app['auth']->forgetGuards();

    $this->actingAs(User::where('email', 'rina.a@nusantara.co.id')->firstOrFail())
        ->post("/avana/shift-swap/{$swap->id}/approve")
        ->assertStatus(422);

    expect($swap->fresh()->status)->toBe(ShiftSwap::STATUS_AWAITING_PARTNER);
});

it('approves a swap where the colleague has no roster row that day', function (): void {
    ShiftSchedule::where('employee_id', $this->partner->id)->whereDate('date', $this->date)->delete();

    $swap = ($this->submit)();
    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertOk();

    ($this->as)($this->managerToken)
        ->postJson("/api/v1/mss/approvals/tukar_shift-{$swap->id}/act", ['action' => 'approve'])
        ->assertOk();

    $tenantId = (int) $swap->tenant_id;

    // The colleague takes the morning; the requester gets the day off they traded for.
    expect($swap->fresh()->status)->toBe(ShiftSwap::STATUS_APPROVED)
        ->and((int) Roster::scheduleFor($tenantId, $this->partner->id, $this->date)->shift_id)->toBe($this->pagi->id)
        ->and(Roster::scheduleFor($tenantId, $this->requester->id, $this->date)->shift_id)->toBeNull();
});

it('swaps what the roster holds when it was set to a day off after the request', function (): void {
    $swap = ($this->submit)();
    ($this->as)($this->partnerToken)->postJson("/api/v1/me/shift-swaps/{$swap->id}/accept")->assertOk();

    // HR gave the colleague the day off before the manager decided.
    ShiftSchedule::where('employee_id', $this->partner->id)->whereDate('date', $this->date)->update(['shift_id' => null]);

    ($this->as)($this->managerToken)
        ->postJson("/api/v1/mss/approvals/tukar_shift-{$swap->id}/act", ['action' => 'approve'])
        ->assertOk();

    $tenantId = (int) $swap->tenant_id;

    expect((int) Roster::scheduleFor($tenantId, $this->partner->id, $this->date)->shift_id)->toBe($this->pagi->id)
        ->and(Roster::scheduleFor($tenantId, $this->requester->id, $this->date)->shift_id)->toBeNull();
});
