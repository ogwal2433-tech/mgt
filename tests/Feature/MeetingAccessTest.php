<?php

use App\Models\Meeting;
use App\Models\MeetingInvitation;
use App\Models\User;

function makeMeeting(User $host, string $title, array $overrides = []): Meeting
{
    return Meeting::create(array_merge([
        'title' => $title,
        'host_user_id' => $host->id,
        'access_mode' => Meeting::MODE_STAFF,
        'scheduled_at' => now(),
        'link_expires_at' => now()->addDay(),
        'status' => Meeting::STATUS_SCHEDULED,
    ], $overrides));
}

it('lets the system administrator see the records of all meetings', function () {
    $admin = makeUser('system_admin');
    $host = makeUser('technical_staff');
    $theirs = makeMeeting($host, 'Hosted by technical staff');
    $mine = makeMeeting($admin, 'Hosted by the administrator');

    $this->actingAs($admin)->get('/meetings')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Meetings/Index')
            ->where('canSeeAllMeetings', true)
            ->where('meetings.total', 2)
            ->has('meetings.data', 2)
            ->where('meetings.data.0.id', $mine->id)
            ->where('meetings.data.1.id', $theirs->id)
        );
});

it('lets meetings.manage holders (managing director) see all meetings', function () {
    $md = makeUser('managing_director');
    $host = makeUser('hr');
    $theirs = makeMeeting($host, 'Hosted by HR');

    $this->actingAs($md)->get('/meetings')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Meetings/Index')
            ->where('canSeeAllMeetings', true)
            ->where('meetings.data.0.id', $theirs->id)
        );
});

it('limits regular staff to meetings they host or are invited to', function () {
    $staff = makeUser('technical_staff');
    $host = makeUser('hr');
    $theirs = makeMeeting($host, 'Not for this staff member');
    $invited = makeMeeting($host, 'Invited meeting');
    MeetingInvitation::create(['meeting_id' => $invited->id, 'user_id' => $staff->id, 'email' => $staff->email]);
    $mine = makeMeeting($staff, 'My own meeting');

    $this->actingAs($staff)->get('/meetings')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Meetings/Index')
            ->where('canSeeAllMeetings', false)
            ->where('meetings.total', 2)
            ->has('meetings.data', 2)
            ->where('meetings.data.0.id', $mine->id)
            ->where('meetings.data.1.id', $invited->id)
            ->missing('meetings.data.2')
        );

    // The other host's staff-only meeting stays forbidden individually too.
    $this->actingAs($staff)->get("/meetings/{$theirs->id}")->assertForbidden();
});

it('paginates the administrator all-meetings list at 15 per page', function () {
    $admin = makeUser('system_admin');
    $host = makeUser('technical_staff');

    for ($i = 1; $i <= 16; $i++) {
        makeMeeting($host, "Company meeting {$i}");
    }

    $this->actingAs($admin)->get('/meetings')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Meetings/Index')
            ->where('meetings.total', 16)
            ->where('meetings.current_page', 1)
            ->where('meetings.last_page', 2)
            ->has('meetings.data', 15)
        );

    $this->actingAs($admin)->get('/meetings?page=2')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Meetings/Index')
            ->where('meetings.current_page', 2)
            ->has('meetings.data', 1)
        );
});
