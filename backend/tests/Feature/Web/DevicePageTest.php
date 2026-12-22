<?php

namespace Tests\Feature\Web;

use App\Models\Terminal;
use App\Models\User;
use App\Modules\Access\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DevicePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_school_roles_see_devices_menu_and_only_their_school_terminals(): void
    {
        $this->travelTo(now()->startOfSecond());
        $school = $this->school('own');
        $otherSchool = $this->school('other');
        $online = Terminal::create([
            'school_id' => $school, 'device_id' => 10001,
            'ip' => '192.168.1.10', 'mac_addr' => 'AA:BB:CC:DD:EE:01', 'time' => now(),
        ]);
        $offline = Terminal::create([
            'school_id' => $school, 'device_id' => 10002, 'time' => now()->subMinutes(16),
        ]);
        Terminal::create(['school_id' => $otherSchool, 'device_id' => 90001]);
        Terminal::create(['school_id' => null, 'device_id' => 90002]);

        foreach (['teacher', 'director'] as $code) {
            $this->actingAs($this->user($code, $school));
            $this->get(route('profile.edit'))->assertOk()
                ->assertSee('href="'.route('devices.index').'"', false);
            $this->get(route('devices.index', ['school_id' => $otherSchool]))->assertOk()
                ->assertViewHas('terminals', fn ($terminals) => $terminals->pluck('id')->all() === [$online->id, $offline->id])
                ->assertSee('10001')->assertSee('10002')->assertDontSee('90001')->assertDontSee('90002')
                ->assertSee('192.168.1.10')->assertSee('AA:BB:CC:DD:EE:01')
                ->assertSee($online->time->format('d.m.Y H:i:s'))
                ->assertSee(__('ui.devices_page.online'))->assertSee(__('ui.devices_page.offline'))
                ->assertSee('background:#e8f7ee', false)->assertSee('background:#fcecee', false);
        }
    }

    public function test_school_roles_see_empty_state(): void
    {
        $school = $this->school('empty');
        foreach (['teacher', 'director'] as $code) {
            $this->actingAs($this->user($code, $school))->get(route('devices.index'))->assertOk()
                ->assertSee(__('ui.devices_page.empty'));
        }
    }

    public function test_guest_and_school_roles_without_school_cannot_view_devices(): void
    {
        $this->get(route('devices.index'))->assertRedirect(route('login'));
        foreach (['teacher', 'director'] as $code) {
            $this->actingAs($this->user($code))->get(route('devices.index'))
                ->assertRedirect(route('auth.pending', ['reason' => 'school']));
        }
    }

    public function test_administrators_keep_devices_menu_and_access_to_all_terminals(): void
    {
        Terminal::create(['school_id' => $this->school('one'), 'device_id' => 10001]);
        Terminal::create(['school_id' => $this->school('two'), 'device_id' => 10002]);
        foreach (['super_admin', 'support_admin'] as $code) {
            $this->actingAs($this->user($code))->get(route('devices.index'))->assertOk()
                ->assertSee('href="'.route('devices.index').'"', false)
                ->assertViewHas('terminals', fn ($terminals) => $terminals->total() === 2);
        }
    }

    private function user(string $code, ?int $school = null): User
    {
        $user = User::factory()->create(['school_id' => $school]);
        $user->roles()->attach(Role::firstOrCreate(['code' => $code], ['name' => $code]));

        return $user;
    }

    private function school(string $code): int
    {
        $region = DB::table('regions')->insertGetId(['name' => $code, 'code' => $code]);
        $district = DB::table('districts')->insertGetId(['name' => $code, 'code' => $code, 'region_id' => $region]);

        return DB::table('schools')->insertGetId(['name' => $code, 'code' => $code, 'district_id' => $district]);
    }
}
