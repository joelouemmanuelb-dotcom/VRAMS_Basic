<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    private string $adminOldCode = 'admin-test-old-123';
    private string $staffOldCode = 'staff-test-old-123';

    protected function setUp(): void
    {
        parent::setUp();

        // Create predictable test credentials for both roles.
        DB::table('access_credentials')->updateOrInsert(
            ['role' => 'admin'],
            [
                'password_hash' => Hash::make($this->adminOldCode),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        DB::table('access_credentials')->updateOrInsert(
            ['role' => 'staff'],
            [
                'password_hash' => Hash::make($this->staffOldCode),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function test_admin_can_verify_current_code_and_see_new_code_form(): void
    {
        $response = $this
            ->withSession(['vrams_access_role' => 'admin'])
            ->post(route('password.verify'), [
                'current_code' => $this->adminOldCode,
            ]);

        $response->assertRedirect(route('password.change'));

        $this->get(route('password.change'))
            ->assertOk()
            ->assertSee('Step 2: Set New Security Code');
    }

    public function test_incorrect_current_code_does_not_unlock_new_code_form(): void
    {
        $this->withSession(['vrams_access_role' => 'admin'])
            ->post(route('password.verify'), [
                'current_code' => 'incorrect-code',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('current_code');

        $this->get(route('password.change'))
            ->assertOk()
            ->assertDontSee('name="new_code"');
    }

    public function test_admin_can_change_admin_code_without_changing_staff_code(): void
    {
        $newCode = 'admin-test-new-456';

        $this->withSession(['vrams_access_role' => 'admin'])
            ->post(route('password.verify'), [
                'current_code' => $this->adminOldCode,
            ])
            ->assertRedirect(route('password.change'));

        $response = $this->post(route('password.update'), [
            'new_code' => $newCode,
            'new_code_confirmation' => $newCode,
        ]);

        $response->assertRedirect(route('access.show'));

        $adminHash = DB::table('access_credentials')
            ->where('role', 'admin')
            ->value('password_hash');

        $staffHash = DB::table('access_credentials')
            ->where('role', 'staff')
            ->value('password_hash');

        $this->assertTrue(Hash::check($newCode, $adminHash));
        $this->assertTrue(Hash::check($this->staffOldCode, $staffHash));

        $response->assertSessionMissing('vrams_access_role');
    }

    public function test_staff_can_change_staff_code_without_changing_admin_code(): void
    {
        $newCode = 'staff-test-new-456';

        $this->withSession(['vrams_access_role' => 'staff'])
            ->post(route('password.verify'), [
                'current_code' => $this->staffOldCode,
            ])
            ->assertRedirect(route('password.change'));

        $response = $this->post(route('password.update'), [
            'new_code' => $newCode,
            'new_code_confirmation' => $newCode,
        ]);

        $response->assertRedirect(route('access.show'));

        $adminHash = DB::table('access_credentials')
            ->where('role', 'admin')
            ->value('password_hash');

        $staffHash = DB::table('access_credentials')
            ->where('role', 'staff')
            ->value('password_hash');

        $this->assertTrue(Hash::check($this->adminOldCode, $adminHash));
        $this->assertTrue(Hash::check($newCode, $staffHash));

        $response->assertSessionMissing('vrams_access_role');
    }

    public function test_password_cannot_be_changed_without_current_code_verification(): void
    {
        $newCode = 'admin-test-new-456';

        $response = $this
            ->withSession(['vrams_access_role' => 'admin'])
            ->post(route('password.update'), [
                'new_code' => $newCode,
                'new_code_confirmation' => $newCode,
            ]);

        $response->assertRedirect(route('password.change'));
        $response->assertSessionHasErrors('current_code');

        $adminHash = DB::table('access_credentials')
            ->where('role', 'admin')
            ->value('password_hash');

        $this->assertTrue(Hash::check($this->adminOldCode, $adminHash));
    }

    public function test_guest_cannot_access_change_password_page(): void
    {
        $this->withSession(['vrams_access_role' => 'guest'])
            ->get(route('password.change'))
            ->assertForbidden();
    }

    public function test_new_code_must_be_at_least_eight_characters_and_confirmed(): void
    {
        $this->withSession(['vrams_access_role' => 'admin'])
            ->post(route('password.verify'), [
                'current_code' => $this->adminOldCode,
            ])
            ->assertRedirect(route('password.change'));

        $this->post(route('password.update'), [
            'new_code' => 'short',
            'new_code_confirmation' => 'different',
        ])->assertSessionHasErrors([
            'new_code',
        ]);

        $adminHash = DB::table('access_credentials')
            ->where('role', 'admin')
            ->value('password_hash');

        $this->assertTrue(Hash::check($this->adminOldCode, $adminHash));
    }
}
