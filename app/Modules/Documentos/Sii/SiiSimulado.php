<?php

namespace App\Modules\Documentos\Sii;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Simulación del servicio "Registro de reclamo a DTE" del SII: no sale a internet.
 * Se reemplaza por el cliente real (con certificado digital) cuando se habilite.
 */
class SiiSimulado implements ClienteSii
{
    public function registrarAccion(string $rutEmisor, int $tipoDte, int $folio, string $codigo): string
    {
        $id = 'SIM-'.Str::upper(Str::random(10));
        Log::info('SII simulado: acción sobre DTE', compact('rutEmisor', 'tipoDte', 'folio', 'codigo', 'id'));

        return $id;
    }
}
