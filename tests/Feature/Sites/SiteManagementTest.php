<?php

namespace Tests\Feature\Sites;

use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_list_organization_sites(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        Site::create([
            'organization_id' => $user->organization_id,
            'name' => 'Main Hospital',
            'location' => 'Gaza',
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/sites');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Main Hospital')
            ->assertJsonFragment([
                'name' => 'Main Hospital',
            ]);
    }

    public function test_user_cannot_see_other_organization_sites(): void
    {
        // إنشاء مؤسستين
        $organization1 = new Organization;
        $organization1->name = 'Organization One';
        $organization1->save();

        $organization2 = new Organization;
        $organization2->name = 'Organization Two';
        $organization2->save();

        // إنشاء مستخدم تابع للمؤسسة الأولى
        $user = User::factory()->create([
            'organization_id' => $organization1->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        // موقع تابع للمؤسسة الأولى
        Site::create([
            'organization_id' => $organization1->id,
            'name' => 'Main Hospital',
        ]);

        // موقع تابع للمؤسسة الثانية
        Site::create([
            'organization_id' => $organization2->id,
            'name' => 'Other Hospital',
        ]);

        // طلب المواقع باستخدام مستخدم المؤسسة الأولى
        $response = $this->actingAs($user)
            ->getJson('/api/sites');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Main Hospital')
            ->assertJsonFragment([
                'name' => 'Main Hospital',
            ])
            ->assertJsonMissing([
                'name' => 'Other Hospital',
            ]);
    }

    public function test_maintenance_manager_can_create_site(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        $response = $this->actingAs($user)->postJson('/api/sites', [
            'name' => 'Main Hospital',
            'description' => 'Main medical facility',
            'location' => 'Gaza',
            'organization_id' => 999,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.organization_id', $organization->id)
            ->assertJsonFragment([
                'name' => 'Main Hospital',
                'organization_id' => $organization->id,
            ]);

        $this->assertEquals(
            Site::findOrFail($response->json('data.id'))->toArray(),
            $response->json('data'),
        );

        $this->assertDatabaseHas('sites', [
            'name' => 'Main Hospital',
            'organization_id' => $organization->id,
        ]);
    }

    public function test_technician_cannot_create_site(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'technician',
            'status' => 'active',
        ]);

        $response = $this->actingAs($user)->postJson('/api/sites', [
            'name' => 'New Site',
            'location' => 'Gaza',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('sites', [
            'name' => 'New Site',
        ]);
    }

    public function test_site_name_is_required(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        $response = $this->actingAs($user)->postJson('/api/sites', [
            'description' => 'Main medical facility',
            'location' => 'Gaza',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->assertDatabaseCount('sites', 0);
    }

    public function test_user_can_view_organization_site(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Main Hospital',
            'location' => 'Gaza',
        ]);

        $response = $this->actingAs($user)
            ->getJson("/api/sites/{$site->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $site->id)
            ->assertJsonFragment([
                'id' => $site->id,
                'name' => 'Main Hospital',
            ]);
    }

    public function test_user_cannot_view_other_organization_site(): void
    {
        $organization1 = new Organization;
        $organization1->name = 'Organization One';
        $organization1->save();

        $organization2 = new Organization;
        $organization2->name = 'Organization Two';
        $organization2->save();

        $user = User::factory()->create([
            'organization_id' => $organization1->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        $otherSite = Site::create([
            'organization_id' => $organization2->id,
            'name' => 'Other Hospital',
        ]);

        $response = $this->actingAs($user)
            ->getJson("/api/sites/{$otherSite->id}");

        $response->assertNotFound();
    }

    public function test_maintenance_manager_can_update_site(): void
    {
        // إنشاء مؤسسة
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        // إنشاء مدير صيانة
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        // إنشاء موقع ببيانات قديمة
        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Old Hospital',
            'location' => 'Gaza',
        ]);

        // إرسال طلب تعديل الموقع
        $response = $this->actingAs($user)
            ->patchJson("/api/sites/{$site->id}", [
                'name' => 'Updated Hospital',
            ]);

        // التأكد من نجاح الطلب
        $response->assertOk()
            ->assertJsonPath('data.name', 'Updated Hospital')
            ->assertJsonFragment([
                'name' => 'Updated Hospital',
                'location' => 'Gaza',
            ]);

        // التأكد من حفظ التعديل في قاعدة البيانات
        $this->assertDatabaseHas('sites', [
            'id' => $site->id,
            'name' => 'Updated Hospital',
            'location' => 'Gaza',
        ]);
    }

    public function test_technician_cannot_update_site(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'technician',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Main Hospital',
            'location' => 'Gaza',
        ]);

        $response = $this->actingAs($user)
            ->patchJson("/api/sites/{$site->id}", [
                'name' => 'Updated Hospital',
            ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('sites', [
            'id' => $site->id,
            'name' => 'Main Hospital',
        ]);
    }

    public function test_user_cannot_update_other_organization_site(): void
    {
        // إنشاء مؤسستين
        $organization1 = new Organization;
        $organization1->name = 'Organization One';
        $organization1->save();

        $organization2 = new Organization;
        $organization2->name = 'Organization Two';
        $organization2->save();

        // مدير صيانة تابع للمؤسسة الأولى
        $user = User::factory()->create([
            'organization_id' => $organization1->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        // موقع تابع للمؤسسة الثانية
        $otherSite = Site::create([
            'organization_id' => $organization2->id,
            'name' => 'Other Hospital',
            'location' => 'Gaza',
        ]);

        // محاولة تعديل موقع المؤسسة الثانية
        $response = $this->actingAs($user)
            ->patchJson("/api/sites/{$otherSite->id}", [
                'name' => 'Hacked Hospital',
            ]);

        // لازم يرجع 404
        $response->assertNotFound();

        // التأكد إن بيانات الموقع ما تغيرت
        $this->assertDatabaseHas('sites', [
            'id' => $otherSite->id,
            'organization_id' => $organization2->id,
            'name' => 'Other Hospital',
        ]);
    }

    public function test_site_update_requires_valid_name_when_provided(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Main Hospital',
            'location' => 'Gaza',
        ]);

        // محاولة تحديث الاسم بقيمة فارغة
        $response = $this->actingAs($user)
            ->patchJson("/api/sites/{$site->id}", [
                'name' => '',
            ]);

        // التأكد من رفض البيانات
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        // التأكد من بقاء الاسم القديم في قاعدة البيانات
        $this->assertDatabaseHas('sites', [
            'id' => $site->id,
            'name' => 'Main Hospital',
        ]);
    }

    public function test_site_update_cannot_change_organization_id(): void
    {
        $organization1 = new Organization;
        $organization1->name = 'Organization One';
        $organization1->save();

        $organization2 = new Organization;
        $organization2->name = 'Organization Two';
        $organization2->save();

        $user = User::factory()->create([
            'organization_id' => $organization1->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization1->id,
            'name' => 'Main Hospital',
            'location' => 'Gaza',
        ]);

        // محاولة تعديل الاسم ونقل الموقع لمؤسسة ثانية
        $response = $this->actingAs($user)
            ->patchJson("/api/sites/{$site->id}", [
                'name' => 'Updated Hospital',
                'organization_id' => $organization2->id,
            ]);

        $response->assertOk();

        // الاسم يتغير، لكن المؤسسة تظل كما هي
        $this->assertDatabaseHas('sites', [
            'id' => $site->id,
            'name' => 'Updated Hospital',
            'organization_id' => $organization1->id,
        ]);
    }

    public function test_guest_cannot_update_site(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Main Hospital',
            'location' => 'Gaza',
        ]);

        // محاولة التعديل بدون تسجيل دخول
        $response = $this->patchJson("/api/sites/{$site->id}", [
            'name' => 'Updated Hospital',
        ]);

        // لازم يرجع 401 Unauthorized
        $response->assertUnauthorized();

        // التأكد إن الموقع ما تغير
        $this->assertDatabaseHas('sites', [
            'id' => $site->id,
            'name' => 'Main Hospital',
        ]);
    }

    public function test_inactive_user_cannot_update_site(): void
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'inactive',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Main Hospital',
            'location' => 'Gaza',
        ]);

        // محاولة التعديل باستخدام حساب غير نشط
        $response = $this->actingAs($user)
            ->patchJson("/api/sites/{$site->id}", [
                'name' => 'Updated Hospital',
            ]);

        // الحساب غير النشط ممنوع من الوصول
        $response->assertForbidden();

        // التأكد من عدم تغيير بيانات الموقع
        $this->assertDatabaseHas('sites', [
            'id' => $site->id,
            'name' => 'Main Hospital',
        ]);
    }
}
