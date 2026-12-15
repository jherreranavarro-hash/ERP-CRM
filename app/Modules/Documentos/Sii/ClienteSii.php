<?php

namespace App\Modules\Documentos\Sii;

/** Registro de aceptación o reclamo de un documento recibido ante el SII. */
interface ClienteSii
{
    /** Devuelve el identificador de la respuesta del SII. */
    public function registrarAccion(string $rutEmisor, int $tipoDte, int $folio, string $codigo): string;
}
