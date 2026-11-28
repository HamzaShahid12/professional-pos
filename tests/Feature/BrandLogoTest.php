<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class BrandLogoTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Storage::fake('public');
    }

    private function uploadLogo(User $owner): void
    {
        $this->actingAs($owner)->post('/settings/business', [
            'name' => 'Logo Shop', 'timezone' => 'Asia/Karachi', 'logo' => UploadedFile::fake()->image('logo.png', 120, 120),
        ])->assertSessionHasNoErrors();
    }

    public function test_the_business_logo_is_shared_with_every_page_and_the_login_page(): void
    {
        [$business, $owner] = $this->makeBusiness('Logo Shop');
        $this->uploadLogo($owner);

        // signed in: the brand is the current business
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('brand.name', 'Logo Shop')->where('brand.logo_url', fn ($u) => str_contains($u, '/storage/logos/')));

        // a guest on an installation with one business sees that business's logo on the sign-in page
        auth()->guard('web')->logout();
        $this->flushSession();
        $this->get('/login')->assertOk()->assertInertia(fn ($p) => $p->component('Auth/Login')->where('brand.name', 'Logo Shop')->whereNot('brand.logo_url', null));
    }

    public function test_with_several_businesses_a_guest_only_sees_the_one_last_used_in_that_browser(): void
    {
        [$a, $ownerA] = $this->makeBusiness('Shop A');
        [$b] = $this->makeBusiness('Shop B');

        $this->get('/login')->assertInertia(fn ($p) => $p->where('brand', null));
        $this->withCookie('pos_brand', (string) $a->id)->get('/login')->assertInertia(fn ($p) => $p->where('brand.name', 'Shop A'));
    }
}