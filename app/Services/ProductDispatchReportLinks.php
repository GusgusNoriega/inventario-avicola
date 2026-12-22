<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ProductDispatchReportLinks
{
    private const TABLE = 'enlaces_reportes_despacho';

    public const HOURS = 24;

    public function __construct(private readonly ProductDispatchQuickReportService $reports) {}

    public function publicUrl(): ?string
    {
        $url = rtrim(trim(config('app.product_dispatch_reports_url') ?: config('app.url')), '/');
        $parts = parse_url($url);
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if (! filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
            || $host === 'localhost' || Str::endsWith($host, ['.localhost', '.local', '.test'])
            || (filter_var($host, FILTER_VALIDATE_IP) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE))) {
            return null;
        }

        return $url;
    }

    public function whatsapp(int $companyId, array $report): string
    {
        $base = $this->publicUrl();
        if (! $base) {
            throw ValidationException::withMessages(['url' => 'Configura la dirección pública HTTPS para habilitar WhatsApp.']);
        }
        $phone = $report['client']['phone'];
        if (! $phone) {
            throw ValidationException::withMessages(['telefono' => 'Registra un teléfono de WhatsApp válido para este cliente.']);
        }

        $token = bin2hex(random_bytes(32));
        DB::table(self::TABLE)->where('vence_at', '<=', now())->delete();
        DB::table(self::TABLE)->insert([
            'token_hash' => hash('sha256', $token),
            'empresa_id' => $companyId,
            'sucursal_id' => $report['branch']['id'],
            'cliente_id' => $report['client_id'],
            'puesto' => $report['station'],
            'desde' => $report['period']['from'],
            'hasta' => $report['period']['to'],
            'ultimo_ticket_id' => $report['last_ticket_id'],
            'version' => $report['version'],
            'vence_at' => now()->addHours(self::HOURS),
        ]);

        $url = $base.route('reporte-despacho.publico', ['token' => $token], false);
        $from = CarbonImmutable::parse($report['period']['from'])->format('d/m/Y');
        $to = CarbonImmutable::parse($report['period']['to'])->format('d/m/Y');
        $period = $from === $to ? "del $from" : "del $from al $to";
        $message = "Hola, te compartimos tu reporte de {$report['station_name']} $period.\n"
            .'El enlace permite una sola descarga durante '.self::HOURS." horas.\n".$url;

        return 'https://web.whatsapp.com/send?'.http_build_query([
            'phone' => $phone, 'text' => $message,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function available(string $token): bool
    {
        return $this->validLink($token)->exists();
    }

    public function download(string $token): ?Response
    {
        $link = $this->validLink($token)->first();
        if (! $link) {
            return null;
        }

        $branch = DB::table('sucursales')
            ->where('empresa_id', $link->empresa_id)->where('id', $link->sucursal_id)
            ->where('estado', 'ACTIVO')->first(['id', 'empresa_id', 'nombre', 'zona_horaria']);
        if (! $branch) {
            return null;
        }

        $report = $this->reports->report($branch, [
            'date_from' => $link->desde, 'date_to' => $link->hasta, 'station' => $link->puesto,
        ], $link->cliente_id, $link->ultimo_ticket_id);
        if (! $report || ! hash_equals($link->version, $report['version'])) {
            return null;
        }

        // Renderizar primero conserva el enlace si falla el PDF. Solo una petición
        // puede eliminar la fila vigente y entregar el archivo, incluso en paralelo.
        $pdf = $this->reports->pdf($link->empresa_id, $report);

        return $this->validLink($token)->delete() === 1 ? $pdf : null;
    }

    private function validLink(string $token): Builder
    {
        return DB::table(self::TABLE)->where('token_hash', hash('sha256', $token))->where('vence_at', '>', now());
    }
}
