<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InteractsWithAccessControl;
use Tests\TestCase;

class TicketLogoTest extends TestCase
{
    use InteractsWithAccessControl;
    use RefreshDatabase;

    private const URL = '/api/v1/logo-tickets';

    public function test_only_authorized_roles_can_edit_while_operators_can_print(): void
    {
        $this->get('/configuracion/logo-tickets')->assertRedirect('/login');
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, ['action' => 'restore'])->assertUnauthorized();

        $operator = User::factory()->create();
        $this->grantModules($operator, ['MODULO_DESPACHO_MINORISTA_1']);
        $this->actingAs($operator)->get('/')->assertDontSee(route('logo-tickets'), false);
        $this->get(route('logo-tickets'))->assertForbidden();
        Sanctum::actingAs($operator, ['api']);
        $this->getJson(self::URL)->assertOk()->assertExactJson(['data' => ['width_mm' => 20, 'png' => null]]);
        $this->postJson(self::URL, ['action' => 'restore'])->assertForbidden();
    }

    public function test_logo_is_shared_only_within_the_company_and_can_be_resized_and_restored(): void
    {
        $editor = User::factory()->create();
        $this->grantModules($editor, ['MODULO_LOGO_TICKETS']);
        $this->actingAs($editor)->get('/')->assertOk()->assertSee(route('logo-tickets'), false);
        $this->get(route('logo-tickets'))->assertOk()->assertSee('Seleccionar PNG')->assertSee('Restaurar logo original');
        $other = User::factory()->create();
        $operator = $this->createUserForCompany($editor);
        $file = UploadedFile::fake()->image('marca.png', 90, 50);
        $encoded = base64_encode($file->get());
        Sanctum::actingAs($editor, ['api']);
        $this->post(self::URL, [
            'action' => 'replace', 'logo' => $file, 'width_mm' => 32, 'empresa_id' => $other->empresa_id,
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.png', $encoded);

        Sanctum::actingAs($operator, ['api']);
        $response = $this->getJson(self::URL)->assertOk()
            ->assertExactJson(['data' => ['width_mm' => 32, 'png' => $encoded]]);
        $headers = ['If-None-Match' => $response->headers->get('ETag')];
        $this->getJson(self::URL, $headers)->assertStatus(304);
        Sanctum::actingAs($other, ['api']);
        $this->getJson(self::URL.'?empresa_id='.$editor->empresa_id, $headers)
            ->assertOk()->assertJsonPath('data.png', null);

        Sanctum::actingAs($editor, ['api']);
        $this->postJson(self::URL, ['action' => 'resize', 'width_mm' => 40])
            ->assertOk()->assertJsonPath('data.png', $encoded);
        $this->getJson(self::URL, $headers)->assertOk()->assertJsonPath('data.width_mm', 40);
        $this->postJson(self::URL, ['action' => 'restore'])
            ->assertOk()->assertExactJson(['data' => ['width_mm' => 20, 'png' => null]]);
    }

    public function test_invalid_images_and_widths_cannot_overwrite_settings(): void
    {
        $admin = User::factory()->create();
        $this->makeAdministrator($admin);
        $this->actingAs($admin)->get(route('logo-tickets'))->assertOk();
        Sanctum::actingAs($admin, ['api']);
        $this->postJson(self::URL, ['action' => 'resize', 'width_mm' => 30])->assertOk();
        foreach ([
            UploadedFile::fake()->createWithContent('falso.png', '<svg></svg>'),
            UploadedFile::fake()->image('foto.jpg'),
            UploadedFile::fake()->image('grande.png', 3001, 20),
            UploadedFile::fake()->image('pesado.png')->size(2049),
        ] as $file) {
            $this->post(self::URL, [
                'action' => 'replace', 'logo' => $file, 'width_mm' => 18,
            ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('logo');
        }
        $this->postJson(self::URL, ['action' => 'replace', 'width_mm' => 12])->assertUnprocessable();
        $this->postJson(self::URL, ['action' => 'resize', 'width_mm' => 56])->assertUnprocessable();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.width_mm', 30);
    }
}
