<?php

namespace Tests\Feature;

use App\Models\Balanza;
use App\Models\ProductoDespacho;
use App\Models\TicketDespachoProducto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesDispatchReportClients;
use Tests\Support\InteractsWithAccessControl;
use Tests\TestCase;

class ProductDispatchWholesaleReportTest extends TestCase
{
    use CreatesDispatchReportClients;
    use InteractsWithAccessControl;
    use RefreshDatabase;

    private const VIEW = '/despacho-productos/reporte-mayorista';

    private const API = '/api/v1'.self::VIEW;

    private const PDF = self::VIEW.'/pdf';

    private const RECEIPTS = '/api/v1/despacho-productos/recepciones';

    private const LABEL = self::RECEIPTS.'/codigo-barras/';

    private User $user;

    private ProductoDespacho $turkey;

    protected function setUp(): void
    {
        parent::setUp();
        config(['directory.public_access' => false]);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:30:00', 'America/Lima'));
        $this->user = User::factory()->create();
        $this->user->update(['sucursal_id' => $this->branch($this->user)]);
        $this->grantModules($this->user, ['MODULO_DESPACHO_PRODUCTOS']);
        Sanctum::actingAs($this->user, ['api']);
        $this->turkey = $this->product('Pavo');
    }

    public function test_receipts_and_dispatches_follow_their_own_dates_and_keep_original_weights_prices_and_barcodes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 23:59:59', 'America/Lima'));
        $yesterday = $this->receive($this->turkey, '2.125');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 00:00:00', 'America/Lima'));
        $today = $this->receive($this->turkey, '1.234');
        $eggs = $this->product('Huevo', ProductoDespacho::PRICE_MODE_UNIT);
        $unit = $this->receive($eggs, '0.999');
        $this->receive($this->product('Gallina'), '1.001');
        $truck = $this->dispatch([$yesterday, $today, $unit]);
        $this->turkey->update(['nombre' => 'Pavo nuevo', 'precio_venta' => '42.00', 'estado' => ProductoDespacho::STATUS_INACTIVE]);

        $this->getJson(self::API)->assertOk()
            ->assertJsonPath('data.period', ['from' => '2026-12-15', 'to' => '2026-12-15'])
            ->assertJsonPath('data.summary.received_count', 3)
            ->assertJsonPath('data.summary.received_weight_kg', '3.234')
            ->assertJsonPath('data.summary.dispatched_count', 3)
            ->assertJsonPath('data.summary.dispatched_weight_kg', '4.358')
            ->assertJsonPath('data.summary.ticket_count', 1)
            ->assertJsonPath('data.summary.product_count', 3)
            ->assertJsonPath('data.summary.amounts.0.amount', '43.59')
            ->assertJsonPath('data.products.0.product_name', 'Gallina')
            ->assertJsonPath('data.products.0.dispatched_count', 0)
            ->assertJsonPath('data.products.1.amounts.0.amount', '10.00')
            ->assertJsonPath('data.products.2.product_name', 'Pavo')
            ->assertJsonPath('data.products.2.received_weight_kg', '1.234')
            ->assertJsonPath('data.products.2.dispatched_weight_kg', '3.359')
            ->assertJsonPath('data.details', []);

        $filter = '?product_id='.$this->turkey->id;
        $this->getJson(self::API.$filter.'&section=receipts')->assertOk()
            ->assertJsonCount(1, 'data.products')
            ->assertJsonCount(1, 'data.details')
            ->assertJsonPath('data.details.0.barcode', $today['barcode'])
            ->assertJsonPath('data.details.0.date_time', '2026-12-15 00:00:00')
            ->assertJsonPath('data.details.0.weight_source', 'MANUAL')
            ->assertJsonPath('data.summary.dispatched_count', 0);
        $this->getJson(self::API.$filter.'&section=dispatches')->assertOk()
            ->assertJsonCount(2, 'data.details')
            ->assertJsonPath('data.details.0.barcode', $yesterday['barcode'])
            ->assertJsonPath('data.details.0.weight_kg', '2.125')
            ->assertJsonPath('data.details.0.code', $truck['code'])
            ->assertJsonPath('data.details.0.truck_reference', 'ABC-123')
            ->assertJsonPath('data.details.0.client', TicketDespachoProducto::PUBLIC_SALE_LABEL)
            ->assertJsonPath('data.summary.amounts.0.amount', '33.59')
            ->assertJsonPath('data.summary.received_count', 0);
        $this->getJson(self::API.$filter.'&date_from=2026-12-14&date_to=2026-12-15')->assertOk()
            ->assertJsonPath('data.summary.received_weight_kg', '3.359')
            ->assertJsonPath('data.summary.dispatched_weight_kg', '3.359');
    }

    public function test_reception_keeps_the_original_scale_message_and_counts_each_converted_weight_once(): void
    {
        foreach (['serial' => 'ST,NT,+0001250', 'ble' => 'ST,GS,+1250 g'] as $mode => $frame) {
            $payload = [
                'product_id' => $this->turkey->id,
                'reference_id' => (string) Str::uuid(),
                'weight_source' => Balanza::CODE_PRODUCT_DISPATCH,
                'weight_kg' => '1.250',
                'scale_reading' => [
                    'connection_mode' => $mode,
                    'device_name' => 'Balanza de recepción',
                    'raw_frame' => $frame,
                    'captured_at' => now()->toISOString(),
                ],
            ];
            $ticketId = $this->postJson(self::RECEIPTS, $payload)->assertCreated()
                ->assertJsonPath('data.ticket.weight_kg', '1.250')->json('data.ticket.id');
            $this->postJson(self::RECEIPTS, $payload)->assertOk()
                ->assertJsonPath('data.already_registered', true);
            $this->assertDatabaseHas('lecturas_balanza', [
                'id' => DB::table('recepciones_despacho_productos')->where('id', $ticketId)->value('lectura_balanza_id'),
                'modo_conexion' => $mode,
                'trama_cruda' => $frame,
                'peso_kg' => 1.25,
            ]);
        }

        $this->assertDatabaseCount('lecturas_balanza', 2);
        $this->getJson(self::API)->assertOk()
            ->assertJsonPath('data.summary.received_count', 2)
            ->assertJsonPath('data.summary.received_weight_kg', '2.500');
    }

    public function test_a_deleted_truck_ticket_does_not_consume_or_duplicate_a_receipt_and_currencies_stay_separate(): void
    {
        $label = $this->receive($this->turkey);
        $deleted = $this->dispatch([$label]);
        DB::table('tickets_despacho_productos')->where('id', $deleted['id'])->update(['estado' => TicketDespachoProducto::STATUS_DELETED]);
        $this->getJson(self::API)->assertOk()
            ->assertJsonPath('data.summary.received_count', 1)
            ->assertJsonPath('data.summary.dispatched_count', 0);

        $this->dispatch([$label]);
        $other = $this->dispatch([$this->receive($this->turkey, '3.000')]);
        DB::table('tickets_despacho_productos')->where('id', $other['id'])->update(['moneda' => 'USD']);
        $this->getJson(self::API)->assertOk()
            ->assertJsonPath('data.summary.received_count', 2)
            ->assertJsonPath('data.summary.dispatched_count', 2)
            ->assertJsonPath('data.summary.ticket_count', 2)
            ->assertJsonPath('data.summary.product_count', 1)
            ->assertJsonPath('data.products.0.amounts', [
                ['currency' => 'PEN', 'amount' => '10.00'],
                ['currency' => 'USD', 'amount' => '30.00'],
            ]);
    }

    public function test_deleting_a_receipt_invalidates_its_barcode_and_updates_history_totals_and_the_pdf(): void
    {
        $request = [
            'reference_id' => (string) Str::uuid(), 'product_id' => $this->turkey->id,
            'weight_kg' => '3.124', 'weight_source' => 'MANUAL',
        ];
        $ticket = $this->postJson(self::RECEIPTS, $request)->assertCreated()->json('data.ticket');
        $barcode = $ticket['barcode_value'];
        $other = $this->receive($this->turkey, '1.200');
        $this->getJson(self::LABEL.$barcode)->assertOk()->assertJsonPath('data.ticket.dispatch_code', null);
        $this->getJson('/api/v1/despacho-productos/camiones/etiquetas/'.$barcode)->assertOk();
        $this->deleteJson(self::LABEL.$barcode)->assertOk();
        $this->deleteJson(self::LABEL.$barcode)->assertOk();

        $this->assertSoftDeleted('recepciones_despacho_productos', ['id' => $ticket['id']]);
        $audit = DB::table('auditoria_eventos')->where('entidad', 'recepciones_despacho_productos')
            ->where('accion', 'ELIMINAR')->where('entidad_id', $ticket['id'])->sole();
        $this->assertSame($this->user->id, $audit->usuario_id);
        $this->assertSame($barcode, json_decode($audit->datos_antes, true)['barcode_value']);
        $this->getJson(self::RECEIPTS)->assertOk()->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.barcode_value', $other['barcode']);
        $this->getJson(self::LABEL.$barcode)->assertNotFound();
        $this->getJson('/api/v1/despacho-productos/camiones/etiquetas/'.$barcode)->assertNotFound()
            ->assertJsonPath('reason', 'deleted')
            ->assertJsonPath('ticket.code', $ticket['code'])
            ->assertJsonPath('ticket.barcode', $barcode)
            ->assertJsonPath('ticket.deleted_at', now()->toISOString());
        $this->postJson('/api/v1/despacho-productos/camiones/tickets', [
            'draft_id' => (string) Str::uuid(), 'list_number' => 1,
            'items' => [$other, [...$other, 'barcode' => $barcode]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.1.barcode');
        $this->assertDatabaseCount('tickets_despacho_productos', 0);
        $this->postJson(self::RECEIPTS, $request)->assertConflict();
        $this->getJson(self::API)->assertOk()
            ->assertJsonPath('data.summary.received_count', 1)
            ->assertJsonPath('data.products.0.received_weight_kg', '1.200');
        $this->getJson(self::API.'?section=receipts')->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.details.0.barcode', $other['barcode']);

        $report = null;
        View::composer('reports.product-dispatch-wholesale', function ($view) use (&$report): void {
            $report = $view->getData()['report'];
        });
        $this->actingAs($this->user)->get(self::PDF.'?section=receipts')->assertOk();
        $this->assertSame('1.200', $report['summary']['received_weight_kg']);
        $this->assertSame([$other['barcode']], array_column($report['details'], 'barcode'));
        $this->assertNotSame($barcode, $this->receive($this->turkey, '3.124')['barcode']);
    }

    public function test_an_active_dispatch_prevents_removal_until_the_truck_ticket_is_voided(): void
    {
        $label = $this->receive($this->turkey);
        $truck = $this->dispatch([$label]);
        $url = self::LABEL.$label['barcode'];
        $this->getJson(self::RECEIPTS)->assertOk()->assertJsonPath('data.tickets.0.dispatch_code', $truck['code']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.ticket.dispatch_code', $truck['code']);
        $this->getJson(self::API.'?section=receipts')->assertOk()->assertJsonPath('data.details.0.dispatch_code', $truck['code']);
        $this->deleteJson($url)->assertConflict()->assertJsonPath('dispatch_code', $truck['code']);
        $this->assertDatabaseMissing('auditoria_eventos', ['entidad' => 'recepciones_despacho_productos', 'accion' => 'ELIMINAR']);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.summary.received_count', 1)
            ->assertJsonPath('data.summary.dispatched_count', 1);
        $this->deleteJson('/api/v1/despacho-productos/tickets/'.$truck['id'], ['version' => $truck['version']])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.ticket.dispatch_code', null);
        $this->deleteJson($url)->assertOk();
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.products');
        $this->assertDatabaseCount('pesadas_despacho_productos', 1);
    }

    public function test_deleting_a_label_requires_a_valid_barcode_and_access_to_its_company_and_branch(): void
    {
        $barcode = $this->receive($this->turkey)['barcode'];
        $this->deleteJson(self::LABEL.substr($barcode, 0, 12).(((int) $barcode[12] + 1) % 10))->assertUnprocessable();
        $restricted = $this->createUserForCompany($this->user, ['sucursal_id' => $this->user->sucursal_id]);
        Sanctum::actingAs($restricted, ['api']);
        $this->deleteJson(self::LABEL.$barcode)->assertForbidden();
        $other = User::factory()->create();
        $other->update(['sucursal_id' => $this->branch($other)]);
        $this->grantModules($other, ['MODULO_DESPACHO_PRODUCTOS']);
        Sanctum::actingAs($other, ['api']);
        $this->deleteJson(self::LABEL.$barcode)->assertNotFound();
        $this->getJson('/api/v1/despacho-productos/camiones/etiquetas/'.$barcode)->assertNotFound()
            ->assertJsonPath('reason', 'not_found')
            ->assertJsonPath('ticket', null)
            ->assertJsonMissingPath('data');
        $this->user->update(['sucursal_id' => $this->branch($this->user)]);
        Sanctum::actingAs($this->user, ['api']);
        $this->deleteJson(self::LABEL.$barcode)->assertNotFound();
        $this->assertDatabaseCount('recepciones_despacho_productos', 1);
        $this->assertDatabaseHas('recepciones_despacho_productos', ['deleted_at' => null]);
    }

    public function test_branch_calendar_boundaries_and_scope_apply_to_both_sources(): void
    {
        config(['app.timezone' => 'UTC']);
        foreach (['2026-12-15 04:59:59', '2026-12-15 05:00:00', '2026-12-16 04:59:59', '2026-12-16 05:00:00'] as $time) {
            $truck = $this->dispatch([$this->receive($this->turkey)]);
            DB::table('tickets_despacho_productos')->where('id', $truck['id'])->update(['registrado_at' => $time]);
        }
        $branchId = $this->user->sucursal_id;
        $this->user->update(['sucursal_id' => $this->branch($this->user)]);
        $this->dispatch([$this->receive($this->turkey, '99.999')]);
        $this->user->update(['sucursal_id' => $branchId]);
        $this->getJson(self::API.'?date_from=2026-12-15&section=dispatches')->assertOk()
            ->assertJsonPath('data.summary.ticket_count', 2)
            ->assertJsonPath('data.details.0.date_time', '2026-12-15 23:59:59')
            ->assertJsonPath('data.details.1.date_time', '2026-12-15 00:00:00');
        $this->getJson(self::API.'?date_from=2026-12-15&section=receipts')->assertOk()
            ->assertJsonPath('data.summary.received_count', 4)
            ->assertJsonPath('data.summary.received_weight_kg', '4.000');
    }

    public function test_filtered_pdfs_include_the_full_detail_beyond_the_first_page(): void
    {
        $items = [];
        for ($i = 0; $i < 27; $i++) {
            $items[] = $this->receive($this->turkey, '1.111');
        }
        $this->dispatch([...$items, $this->receive($this->product('Otro'), '2.222')]);
        $query = '?product_id='.$this->turkey->id.'&date_from=2026-12-15&page=2';
        $data = null;
        View::composer('reports.product-dispatch-wholesale', function ($view) use (&$data): void {
            $data = $view->getData();
        });
        $this->actingAs($this->user);
        foreach (['summary' => 'resumen', 'receipts' => 'entradas', 'dispatches' => 'salidas'] as $section => $name) {
            $params = $query.'&section='.$section;
            $api = $this->getJson(self::API.$params)->assertOk()->json('data');
            $response = $this->get(self::PDF.$params)->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('Content-Disposition', 'attachment; filename="reporte-mayorista-'.$name.'-2026-12-15-2026-12-15.pdf"');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertSame('Pavo', $data['filterProduct']);
            $this->assertSame($api['summary'], $data['report']['summary']);
            $this->assertSame($api['products'], $data['report']['products']);
            $this->assertNull($data['report']['pagination']);
            if ($section !== 'summary') {
                $this->assertGreaterThan(1, preg_match_all('~/Type\s*/Page\b~', $response->getContent()));
                $this->assertSame(2, $api['pagination']['last_page']);
                $this->assertCount(2, $api['details']);
                $this->assertCount(27, $data['report']['details']);
                $this->assertSame($api['details'], array_slice($data['report']['details'], 25));
                $this->assertSame(['Pavo'], array_unique(array_column($data['report']['details'], 'product_name')));
            }
        }
    }

    public function test_client_summary_details_and_pdf_exclude_receipts_and_other_trucks_across_pages(): void
    {
        $client = $this->createReportClient('Mercado Central', '20111111111');
        $other = $this->createReportClient('Mercado Central', '20222222222');
        $items = [];
        for ($i = 0; $i < 27; $i++) {
            $items[] = $this->receive($this->turkey, '1.200');
        }
        $truck = $this->dispatch([...$items, $this->receive($this->product('Huevo'))], $client->id);
        $this->dispatch([$this->receive($this->turkey, '3.000')], $other->id);
        $this->dispatch([$this->receive($this->turkey, '4.000')]);
        $this->receive($this->product('Sin despachar'));

        $this->getJson(self::API.'?client_id=')->assertOk()->assertJsonPath('data.summary.received_count', 31)
            ->assertJsonPath('data.summary.dispatched_count', 30)->assertJsonPath('data.summary.ticket_count', 3);
        $this->getJson(self::API.'?section=receipts&client_id=')->assertOk()->assertJsonPath('data.pagination.total', 31);
        $query = '?client_id='.$client->id.'&date_from=2026-12-15&product_id='.$this->turkey->id;
        $this->getJson(self::API.'?client_id='.$client->id)->assertOk()->assertJsonCount(2, 'data.products')
            ->assertJsonPath('data.summary.dispatched_count', 28)->assertJsonPath('data.summary.received_count', 0);
        $summary = $this->getJson(self::API.$query)->assertOk()->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.client.id', $client->id)->assertJsonPath('data.summary.ticket_count', 1)
            ->assertJsonPath('data.summary.dispatched_weight_kg', '32.400')
            ->assertJsonPath('data.summary.amounts.0.amount', '324.00')->json('data.summary');
        $detail = $query.'&section=dispatches&page=2';
        $this->getJson(self::API.$detail)->assertOk()->assertJsonPath('data.summary', $summary)
            ->assertJsonPath('data.pagination.total', 27)->assertJsonCount(2, 'data.details')
            ->assertJsonPath('data.details.0.code', $truck['code'])->assertJsonPath('data.details.1.barcode', $items[26]['barcode']);

        $pdf = null;
        View::composer('reports.product-dispatch-wholesale', function ($view) use (&$pdf): void {
            $pdf = $view->getData()['report'];
        });
        $this->actingAs($this->user);
        foreach ([self::API, self::PDF] as $url) {
            $this->getJson($url.$query.'&section=receipts')->assertUnprocessable()->assertJsonValidationErrors('client_id');
        }
        $this->get(self::PDF.$query)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($summary, $pdf['summary']);
        $this->assertSame($client->numero_documento, $pdf['client']['document']);
        $this->get(self::PDF.$detail)->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="reporte-mayorista-salidas-mercado-central-'.$client->id.'-2026-12-15-2026-12-15.pdf"');
        $this->assertSame($summary, $pdf['summary']);
        $this->assertSame(array_column($items, 'barcode'), array_column($pdf['details'], 'barcode'));
    }

    public function test_a_thousand_receipts_can_be_exported_together_from_the_last_page(): void
    {
        $this->actingAs($this->user);
        $this->receive($this->turkey, '1.123');
        $template = (array) DB::table('recepciones_despacho_productos')->first();
        unset($template['id']);
        foreach (array_chunk(range(2, 1000), 50) as $numbers) {
            DB::table('recepciones_despacho_productos')->insert(array_map(static fn (int $number) => [
                ...$template,
                'codigo' => sprintf('REC-%08d', $number),
                'referencia_externa' => (string) Str::uuid(),
            ], $numbers));
        }

        $query = '?section=receipts&page=40&product_id='.$this->turkey->id;
        $this->getJson(self::API.$query)->assertOk()
            ->assertJsonCount(25, 'data.details')
            ->assertJsonPath('data.pagination.total', 1000)
            ->assertJsonPath('data.summary.received_weight_kg', '1123.000');
        $pdf = $this->get(self::PDF.$query)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertGreaterThan(25, preg_match_all('~/Type\s*/Page\b~', $pdf->getContent()));
    }

    public function test_report_validates_filters_restricts_access_and_includes_inactive_company_products(): void
    {
        $other = $this->product('Producto ajeno', owner: User::factory()->create());
        $this->turkey->update(['estado' => ProductoDespacho::STATUS_INACTIVE]);
        $this->actingAs($this->user)->get(self::VIEW)->assertOk()
            ->assertSee('Recepción mayorista')->assertSee('Despacho en camiones')
            ->assertSee('id="prdDialog"', false)->assertSee('Eliminar ticket de recepción')
            ->assertSee('name="product_id"', false)->assertSee('Pavo (inactivo)')->assertDontSee('Producto ajeno')
            ->assertSee('Descargar PDF')->assertSee(route('despacho-productos.reporte-mayorista.pdf'), false);
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.products')
            ->assertJsonPath('data.summary.received_weight_kg', '0.000');
        foreach ([self::API, self::PDF] as $path) {
            $this->getJson($path.'?date_from=2026-12-16&date_to=2026-12-15&section=invalid&page=0&product_id='.$other->id)
                ->assertUnprocessable()->assertJsonValidationErrors(['date_to', 'section', 'page', 'product_id']);
        }
        $restricted = $this->createUserForCompany($this->user, ['sucursal_id' => $this->user->sucursal_id]);
        $this->actingAs($restricted);
        Sanctum::actingAs($restricted, ['api']);
        foreach ([self::API, self::VIEW, self::PDF] as $path) {
            $this->getJson($path)->assertForbidden();
        }
    }

    private function branch(User $owner): int
    {
        return DB::table('sucursales')->insertGetId([
            'empresa_id' => $owner->empresa_id, 'codigo' => Str::random(8), 'nombre' => 'Sucursal principal',
            'zona_horaria' => 'America/Lima', 'estado' => 'ACTIVO',
        ]);
    }

    private function product(string $name, string $mode = ProductoDespacho::PRICE_MODE_KG, ?User $owner = null): ProductoDespacho
    {
        $owner ??= $this->user;

        return ProductoDespacho::query()->create([
            'empresa_id' => $owner->empresa_id, 'nombre' => $name, 'nombre_normalizado' => mb_strtolower($name),
            'modo_precio' => $mode, 'precio_venta' => '10.0000', 'merma_gramos_unidad' => 0,
            'estado' => ProductoDespacho::STATUS_ACTIVE, 'created_by' => $owner->id, 'updated_by' => $owner->id,
        ]);
    }

    private function receive(ProductoDespacho $product, string $weight = '1.000'): array
    {
        $ticket = $this->postJson('/api/v1/despacho-productos/recepciones', [
            'reference_id' => (string) Str::uuid(), 'product_id' => $product->id,
            'weight_kg' => $weight, 'weight_source' => 'MANUAL',
        ])->assertCreated()->json('data.ticket');

        return ['barcode' => $ticket['barcode_value'], 'price_mode' => $product->modo_precio, 'unit_price' => $product->precio_venta];
    }

    private function dispatch(array $items, ?int $clientId = null): array
    {
        return $this->postJson('/api/v1/despacho-productos/camiones/tickets', [
            'client_id' => $clientId,
            'draft_id' => (string) Str::uuid(), 'list_number' => 1, 'truck_reference' => 'ABC-123', 'items' => $items,
        ])->assertCreated()->json('data');
    }
}
