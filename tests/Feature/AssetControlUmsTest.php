<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AssetControlUmsTest extends TestCase
{
    use RefreshDatabase;

    private const EMPLOYEE = ['emp_code' => 'TEST-001'];

    private const ACTIVE = '/api/ums/users/active';

    private const INACTIVE = '/api/ums/users/inactive';

    private const CHECK = '/api/ums/users/access-check';

    protected function beforeRefreshingDatabase(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['ums.api_secret_key' => 'test-key']);
        $this->withHeader('X-UMS-API-KEY', 'test-key');

        Role::create(['name' => 'admin', 'guard_name' => 'web']);
        Role::create(['name' => 'Cashier', 'guard_name' => 'web']);
        Branch::create(['branch_code' => 'MM-101']);
        Branch::create(['branch_code' => 'MM-102']);
    }

    private function payload(): array
    {
        return self::EMPLOYEE + [
            'role_name' => 'Admin',
            'branch_shortcodes' => ['MM-102', 'MM-101'],
            'employee' => ['name' => 'Test User', 'department' => 'IT', 'position' => 'Officer'],
        ];
    }

    public function test_api_key_is_required(): void
    {
        $this->postJson('/api/ums/check')->assertOk()->assertJsonPath('success', true);
        $this->withHeader('X-UMS-API-KEY', 'wrong')->postJson(self::ACTIVE, $this->payload())->assertUnauthorized();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_activation_and_role_replacement_preserve_existing_password(): void
    {
        $this->postJson(self::CHECK, self::EMPLOYEE)->assertOk()->assertJsonPath('data.account_status', 'not_found');
        $this->postJson(self::INACTIVE, self::EMPLOYEE)->assertNotFound();
        $this->postJson(self::ACTIVE, $this->payload())->assertOk()->assertJsonPath('data.status', 1);
        $user = User::sole();
        $this->assertTrue(Hash::check('TEST-001', $user->password));
        $this->assertSame('IT', $user->department);
        $this->assertSame('MM-102', $user->branches->branch_code);
        $this->assertTrue($user->hasRole('admin'));
        $this->postJson(self::CHECK, self::EMPLOYEE)->assertOk()->assertJsonPath('data.has_access', true);

        $user->update(['password' => 'changed-password', 'type' => 'superadmin']);
        $hash = $user->password;
        $this->postJson(self::INACTIVE, self::EMPLOYEE)->assertOk()->assertJsonPath('data.status', 0);
        $this->postJson(self::INACTIVE, self::EMPLOYEE)->assertOk()->assertJsonPath('message', 'User is already inactive.');
        $this->postJson(self::CHECK, self::EMPLOYEE)->assertOk()
            ->assertJsonPath('data.account_status', 'inactive')->assertJsonPath('data.has_access', false);

        $update = self::EMPLOYEE + ['role_name' => 'Cashier', 'branch_shortcodes' => ['MM-101']];
        $this->postJson(self::ACTIVE, $update)->assertOk()->assertJsonPath('data.status', 1);
        $user = User::sole();
        $this->assertSame($hash, $user->password);
        $this->assertSame('Test User', $user->name);
        $this->assertSame('MM-101', $user->branches->branch_code);
        $this->assertSame(['Cashier'], $user->getRoleNames()->all());
        $this->assertNotSame('superadmin', $user->type);
    }

    public function test_missing_employee_invalid_role_or_ambiguous_branch_cannot_change_accounts(): void
    {
        $payload = $this->payload();
        unset($payload['employee']);
        $this->postJson(self::ACTIVE, $payload)->assertUnprocessable();
        $this->assertDatabaseCount('users', 0);

        $this->postJson(self::ACTIVE, $this->payload())->assertOk();
        $this->postJson(self::INACTIVE, self::EMPLOYEE)->assertOk();
        Role::create(['name' => 'Other', 'guard_name' => 'api']);
        $this->postJson(self::ACTIVE, ['role_name' => 'Other'] + $payload)->assertUnprocessable();
        $this->postJson(self::ACTIVE, ['branch_shortcodes' => ['UNKNOWN', 'MM-101']] + $payload)->assertUnprocessable();
        Branch::create(['branch_code' => 'MM-102']);
        $this->postJson(self::ACTIVE, $payload)->assertConflict();
        $this->assertSame('0', User::sole()->status);
        $this->assertTrue(User::sole()->hasRole('admin'));
    }

    public function test_deactivation_blocks_login_and_invalidates_existing_sessions(): void
    {
        $this->postJson(self::ACTIVE, $this->payload())->assertOk();
        $credentials = self::EMPLOYEE + ['password' => 'TEST-001', 'remember' => true];
        $this->post('/login', $credentials)->assertRedirect('/home');
        $this->assertAuthenticated();
        $this->assertNotEmpty(User::sole()->remember_token);
        $this->postJson(self::INACTIVE, self::EMPLOYEE)->assertOk();
        $user = User::sole();
        $this->assertNull($user->remember_token);
        $this->actingAs($user)->get('/')->assertRedirect('/login');
        $this->assertGuest();
        $this->post('/login', $credentials)->assertSessionHas('error', 'Your account is inactive.');
        $this->assertGuest();
    }

    public function test_access_check_requires_a_web_role_and_recognized_status(): void
    {
        $this->postJson(self::ACTIVE, $this->payload())->assertOk();
        $user = User::sole();
        $user->syncRoles([]);
        $this->postJson(self::CHECK, self::EMPLOYEE)->assertOk()->assertJsonPath('data.has_access', false);
        $user->update(['status' => 'invalid']);
        $this->postJson(self::CHECK, self::EMPLOYEE)->assertConflict()->assertJsonPath('data.account_status', 'unknown');
    }
}
