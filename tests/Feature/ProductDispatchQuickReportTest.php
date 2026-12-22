<?php

namespace Tests\Feature;

use App\Models\Tercero;
use App\Models\TicketDespachoProducto;
use App\Models\User;
use App\Services\ProductDispatchReportPdf;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\Support\CreatesDispatchReportClients;
use Tests\Support\CreatesProductDispatchReportTickets;
use Tests\Support\InteractsWithAccessControl;
use Tests\TestCase;

class ProductDispatchQuickReportTest extends TestCase
{
    use CreatesDispatchReportClients;
    use CreatesProductDispatchReportTickets;
    use InteractsWithAccessControl;
    use RefreshDatabase;

    private const URL = '/despacho-productos/reportes-rapidos';

    private User $user;

    private Tercero $client;

    private int $branchId;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC', 'app.product_dispatch_reports_url' => 'https://reportes.example.com']);
        $this->travelTo(CarbonImmutable::parse('2026-12-23 03:00:00 UTC'));
        $this->user = User::factory()->create();
        $this->branchId = $this->createBranch($this->user->empresa_id);
        $this->user->update(['sucursal_id' => $this->branchId]);
        $this->grantModules($this->user, ['MODULO_DESPACHO_PRODUCTOS']);
        $this->actingAs($this->user);
        $this->productId = $this->createProduct('Pavo');
        $this->client = $this->createReportClient('Mercado Central', '20123456789');
        $this->client->update(['telefono' => '987654321']);
    }

    public function test_today_matches_the_branch_calendar_and_only_lists_customers_with_valid_tickets_in_the_selected_station(): void
    {
        $this->sale(at: '2026-12-22 05:00:00');
        $this->sale(at: '2026-12-23 04:59:59');
        $this->sale(at: '2026-12-23 05:00:00');
        $this->sale(at: '2026-12-22 04:59:59');
        $this->sale(extra: ['estado' => TicketDespachoProducto::STATUS_DELETED]);
        $this->sale(extra: ['sucursal_id' => $this->createBranch($this->user->empresa_id)]);
        $this->createTicket('2026-12-22 15:00:00', [[]]);
        $other = $this->createReportClient('Bodega Sur', '20999999999');
        $this->sale($other, ['puesto' => 2]);
        $this->sale($other, ['puesto' => 3, 'referencia_camion' => 'Placa ABC-111']);

        $today = $this->get(self::URL)->assertOk()
            ->assertSee('Reportes rápidos')->assertSee('Vista previa del PDF')
            ->assertSee('Enviar por WhatsApp')->assertSee('Descargar PDF')
            ->assertSee('Mercado Central')->assertSee('2 tickets')->assertSee('+51987654321')
            ->assertDontSee('Bodega Sur')->assertDontSee('Venta al público');
        $this->assertSame('2026-12-22', $today->viewData('filters')['date_from']);
        $this->assertSame('2026-12-22', $today->viewData('filters')['date_to']);
        $this->assertSame(1, $today->viewData('clients')->total());
        foreach ([2, 3] as $station) {
            $this->get(self::URL.'?station='.$station)->assertOk()->assertSee('Bodega Sur')
                ->assertSee('1 ticket')->assertDontSee('Mercado Central')->assertSee('Sin teléfono');
        }
        $this->get(self::URL.'?date_from=2026-12-21&date_to=2026-12-23')
            ->assertOk()->assertSee('4 tickets');
        $this->get(self::URL.'?date_from=2026-11-01')->assertOk()->assertSee('Sin despachos para mostrar');
    }

    public function test_pagination_and_search_keep_the_selected_module_and_both_dates(): void
    {
        foreach (range(1, 10) as $id) {
            $client = $this->createReportClient(sprintf('Cliente %02d', $id), (string) (20000000000 + $id));
            $this->sale($client, ['puesto' => 2]);
        }
        $query = '?station=2&date_from=2026-12-21&date_to=2026-12-22&buscar=Cliente';
        $page = $this->get(self::URL.$query)->assertOk()->assertSee('Cliente 01')
            ->assertDontSee('Cliente 09')->viewData('clients');
        $this->assertSame(10, $page->total());
        $this->assertSame(2, $page->lastPage());
        parse_str(parse_url($page->nextPageUrl(), PHP_URL_QUERY), $params);
        $this->assertEquals(['station' => '2', 'date_from' => '2026-12-21', 'date_to' => '2026-12-22',
            'buscar' => 'Cliente', 'page' => '2'], $params);
        $this->get($page->nextPageUrl())->assertOk()->assertSee('Cliente 09')->assertDontSee('Cliente 01');
        $this->get(self::URL.'?station=2&buscar=20000000010')->assertOk()
            ->assertSee('Cliente 10')->assertSee('1 resultado');
    }

    public function test_pdf_has_product_totals_variations_and_individual_ticket_lines_without_mixing_customers_stations_or_currencies(): void
    {
        $other = $this->createReportClient('Bodega Sur', '20111111111');
        $this->sale($other);
        $this->sale(extra: ['puesto' => 2]);
        $this->sale(extra: ['estado' => TicketDespachoProducto::STATUS_DELETED]);
        $this->sale(lines: [
            ['quantity' => 2, 'net' => '2.501', 'amount' => '30.01', 'variation' => 'Grande'],
            ['quantity' => 1, 'net' => '1.234', 'amount' => '14.81'],
        ]);
        $this->sale(extra: ['moneda' => 'USD'], lines: [['variation' => 'Grande', 'amount' => '0.10']]);
        $data = null;
        View::composer('reports.product-dispatch-quick', function ($view) use (&$data): void {
            $data = $view->getData()['report'];
        });
        $path = self::URL.'/'.$this->client->id.'/pdf';
        $preview = $this->get($path.'?preview=1')->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Report-Version')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF-', $preview->getContent());
        $this->assertStringStartsWith('inline;', $preview->headers->get('Content-Disposition'));
        $this->assertSame(2, $data['summary']['ticket_count']);
        $this->assertSame('4', $data['summary']['quantity']);
        $this->assertSame('4.735', $data['summary']['net_weight_kg']);
        $this->assertSame([['currency' => 'PEN', 'amount' => '44.82'], ['currency' => 'USD', 'amount' => '0.10']], $data['summary']['amounts']);
        $this->assertSame(['Pavo', 'Pavo · Grande'], array_column($data['products'], 'display_name'));
        $this->assertSame('3', $data['products'][1]['quantity']);
        $this->assertSame(['RG-4', 'RG-4', 'RG-5'], array_column($data['details'], 'code'));
        $this->assertSame([null, '44.82', '0.10'], array_column($data['details'], 'ticket_total'));
        $this->get($path)->assertOk()->assertDownload('despachos-1-mercado-central-'.$this->client->id.'-2026-12-22-2026-12-22.pdf');
        $this->assertDatabaseCount('enlaces_reportes_despacho', 0);
    }

    public function test_whatsapp_uses_the_saved_phone_and_a_single_use_guest_download_not_consumed_by_link_previews(): void
    {
        $this->sale(extra: ['puesto' => 3, 'referencia_camion' => 'ABC-111']);
        $version = $this->version(3);
        $first = $this->link($version, 3);
        $another = $this->link($version, 3);
        $this->assertNotSame($first, $another);
        $this->assertDatabaseHas('enlaces_reportes_despacho', ['token_hash' => hash('sha256', basename($first))]);
        $this->sale(extra: ['puesto' => 3, 'referencia_camion' => 'CAMIÓN POSTERIOR']);
        auth()->logout();
        $this->head($first)->assertOk();
        $this->get($first)->assertOk()->assertSee('Descargar PDF')->assertDontSee('Mercado Central')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($first)->assertOk();
        $this->assertDatabaseCount('enlaces_reportes_despacho', 2);

        $report = null;
        View::composer('reports.product-dispatch-quick', function ($view) use (&$report): void {
            $report = $view->getData()['report'];
        });
        $pdf = $this->post($first, ['station' => 1, 'cliente_id' => 999, 'preview' => 1])
            ->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame('Despacho de camiones', $report['station_name']);
        $this->assertSame(['ABC-111'], array_column($report['details'], 'truck_reference'));
        $this->get($first)->assertGone()->assertSee('Enlace no disponible');
        $this->post($first)->assertGone();
        $this->post($another)->assertOk()->assertDownload();
        $this->assertDatabaseCount('enlaces_reportes_despacho', 0);
    }

    public function test_expiration_changes_and_failed_render_cannot_expose_another_version_or_waste_a_download(): void
    {
        $id = $this->sale();
        $version = $this->version();
        $link = $this->link($version);
        $this->mock(ProductDispatchReportPdf::class)->shouldReceive('render')->once()->andThrow(new \RuntimeException('PDF'));
        $this->post($link)->assertServerError();
        $this->get($link)->assertOk();
        DB::table('pesadas_despacho_productos')->where('ticket_despacho_producto_id', $id)->update(['importe' => '80.00']);
        $this->post($link)->assertGone();
        $this->postJson(self::URL.'/'.$this->client->id.'/whatsapp', ['version' => $version])->assertConflict();

        $this->app->forgetInstance(ProductDispatchReportPdf::class);
        $newLink = $this->link($this->version());
        $this->travel(25)->hours();
        $this->get($newLink)->assertGone();
        $this->post($newLink)->assertGone();
    }

    public function test_a_simultaneous_download_that_finishes_first_prevents_a_second_pdf_response(): void
    {
        $this->sale();
        $link = $this->link($this->version());
        $winner = null;
        $started = false;
        View::composer('reports.product-dispatch-quick', function () use ($link, &$winner, &$started): void {
            if (! $started) {
                $started = true;
                $winner = app(\App\Services\ProductDispatchReportLinks::class)->download(basename($link));
            }
        });

        $this->post($link)->assertGone()->assertDontSee('%PDF-');
        $this->assertStringStartsWith('%PDF-', $winner->getContent());
        $this->assertDatabaseCount('enlaces_reportes_despacho', 0);
    }

    public function test_station_two_uses_the_previewed_dates_and_checks_the_number_shown_before_opening_whatsapp(): void
    {
        $this->sale(extra: ['puesto' => 2], at: '2026-12-01 13:00:00');
        $this->sale(extra: ['puesto' => 2], at: '2026-12-04 04:59:59');
        $this->sale(extra: ['puesto' => 2], at: '2026-12-04 05:00:00');
        $base = self::URL.'/'.$this->client->id;
        $query = '?date_from=2026-12-01&date_to=2026-12-03&station=2';
        $version = $this->getJson($base.'/pdf'.$query.'&preview=1')->assertOk()->headers->get('X-Report-Version');
        $this->postJson($base.'/whatsapp'.$query, ['version' => $version, 'expected_phone' => '51900000000'])
            ->assertConflict();
        $this->assertDatabaseCount('enlaces_reportes_despacho', 0);
        $whatsapp = $this->postJson($base.'/whatsapp'.$query, ['version' => $version, 'expected_phone' => '51987654321'])
            ->assertOk()->json('url');
        parse_str(parse_url($whatsapp, PHP_URL_QUERY), $params);
        $this->assertStringContainsString('Despacho de productos 2 del 01/12/2026 al 03/12/2026', $params['text']);
        $this->assertDatabaseHas('enlaces_reportes_despacho', [
            'puesto' => 2, 'desde' => '2026-12-01', 'hasta' => '2026-12-03', 'ultimo_ticket_id' => 2,
        ]);
    }

    public function test_validates_ranges_contact_and_public_address_and_rejects_out_of_scope_requests(): void
    {
        $this->sale();
        $url = self::URL.'/'.$this->client->id;
        $this->getJson(self::URL.'?station=4')->assertUnprocessable()->assertJsonValidationErrors('station');
        $this->getJson(self::URL.'?date_from=2026-12-22&date_to=2026-12-21')
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
        $this->getJson($url.'/pdf?station=2')->assertNotFound();
        $this->postJson($url.'/whatsapp', [])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->client->update(['telefono' => null]);
        $this->postJson($url.'/whatsapp', ['version' => $this->version(), 'telefono' => '999999999'])
            ->assertUnprocessable()->assertJsonValidationErrors('telefono');
        config(['app.product_dispatch_reports_url' => null, 'app.url' => 'http://127.0.0.1:8000']);
        $this->get(self::URL)->assertOk()->assertSee('dirección pública HTTPS');
        $this->postJson($url.'/whatsapp', ['version' => $this->version()])->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->assertDatabaseCount('enlaces_reportes_despacho', 0);

        $other = User::factory()->create();
        $this->actingAs($other)->getJson(self::URL)->assertForbidden();
        $this->getJson($url.'/pdf')->assertForbidden();
        $this->postJson($url.'/whatsapp')->assertForbidden();
        $this->grantModules($other, ['MODULO_DESPACHO_PRODUCTOS']);
        $this->createBranch($other->empresa_id);
        $this->get(self::URL)->assertOk()->assertDontSee('Mercado Central');
        $this->getJson($url.'/pdf?empresa_id='.$this->user->empresa_id)->assertNotFound();
        $this->postJson($url.'/whatsapp', ['version' => str_repeat('a', 64)])->assertNotFound();
        auth()->logout();
        $this->get(self::URL)->assertRedirect(route('login'));
    }

    private function sale(?Tercero $client = null, array $extra = [], string $at = '2026-12-22 13:30:00', array $lines = [[]]): int
    {
        $client ??= $this->client;

        return $this->createTicket($at, $lines, [
            'cliente_id' => $client->id, 'cliente_nombre_snapshot' => $client->nombre_razon_social,
            'tipo_cliente' => TicketDespachoProducto::CUSTOMER_REGISTERED, ...$extra,
        ]);
    }

    private function version(int $station = 1): string
    {
        return $this->get(self::URL.'/'.$this->client->id.'/pdf?preview=1&station='.$station)
            ->assertOk()->headers->get('X-Report-Version');
    }

    private function link(string $version, int $station = 1): string
    {
        $whatsapp = $this->postJson(self::URL.'/'.$this->client->id.'/whatsapp', [
            'version' => $version, 'station' => $station, 'telefono' => '999999999',
        ])->assertOk()->json('url');
        $this->assertStringStartsWith('https://web.whatsapp.com/send?', $whatsapp);
        parse_str(parse_url($whatsapp, PHP_URL_QUERY), $params);
        $this->assertSame('51987654321', $params['phone']);
        $this->assertStringContainsString('22/12/2026', $params['text']);
        $link = last(explode("\n", $params['text']));
        $this->assertMatchesRegularExpression('~^https://reportes\.example\.com/reporte-despacho/[a-f0-9]{64}$~', $link);

        return parse_url($link, PHP_URL_PATH);
    }
}
