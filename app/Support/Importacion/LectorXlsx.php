<?php

namespace App\Support\Importacion;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Lector mínimo de planillas .xlsx (primera hoja) sin dependencias externas.
 * Devuelve los valores tal como están guardados: textos, números y booleanos.
 * Las fechas llegan como número de serie de Excel; ver self::fecha().
 */
class LectorXlsx
{
    /** @return list<list<string|int|float|bool|null>> filas, columnas desde 0 */
    public static function filas(string $ruta, int $maxFilas = 20000): array
    {
        $zip = new ZipArchive;
        if ($zip->open($ruta) !== true) {
            throw new RuntimeException('El archivo no es una planilla .xlsx válida.');
        }
        try {
            $compartidos = self::textosCompartidos($zip);
            $xml = $zip->getFromName(self::primeraHoja($zip));
            if ($xml === false) {
                throw new RuntimeException('La planilla no tiene hojas legibles.');
            }
        } finally {
            $zip->close();
        }

        $r = new XMLReader;
        $r->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        $filas = [];
        $fila = null;
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'row') {
                if ($r->isEmptyElement) {
                    $filas[] = [];
                } else {
                    $fila = [];
                }
            } elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'row') {
                $filas[] = $fila ?? [];
                $fila = null;
                if (count($filas) > $maxFilas) {
                    throw new RuntimeException("La planilla supera las {$maxFilas} filas permitidas.");
                }
            } elseif ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'c' && $fila !== null) {
                $col = self::columna((string) $r->getAttribute('r'), count($fila));
                $tipo = $r->getAttribute('t');
                $valor = null;
                if (! $r->isEmptyElement) {
                    $texto = '';
                    $enFormula = false;
                    while ($r->read() && ! ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'c')) {
                        if ($r->localName === 'f') {
                            $enFormula = $r->nodeType === XMLReader::ELEMENT && ! $r->isEmptyElement;
                        } elseif (! $enFormula && ($r->nodeType === XMLReader::TEXT || $r->nodeType === XMLReader::CDATA || $r->nodeType === XMLReader::SIGNIFICANT_WHITESPACE)) {
                            $texto .= $r->value;
                        }
                    }
                    $valor = match ($tipo) {
                        's' => $compartidos[(int) $texto] ?? null,
                        'b' => $texto === '1',
                        'str', 'inlineStr', 'e' => $texto,
                        default => $texto === '' ? null : (preg_match('/^-?\d+$/', $texto) ? (int) $texto : (float) $texto),
                    };
                }
                for ($i = count($fila); $i < $col; $i++) {
                    $fila[$i] = null;
                }
                $fila[$col] = $valor;
            }
        }

        return $filas;
    }

    /** Número de serie de Excel (sistema 1900) → Y-m-d. Acepta también textos dd-mm-aaaa o aaaa-mm-dd. */
    public static function fecha(mixed $valor): ?string
    {
        if (is_int($valor) || is_float($valor)) {
            return $valor > 0 && $valor < 2958466 ? gmdate('Y-m-d', (int) round(($valor - 25569) * 86400)) : null;
        }
        $v = trim((string) $valor);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        if (preg_match('#^(\d{1,2})[-/](\d{1,2})[-/](\d{4})$#', $v, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        return null;
    }

    private static function columna(string $ref, int $siguiente): int
    {
        if (! preg_match('/^([A-Z]+)/', $ref, $m)) {
            return $siguiente;
        }
        $n = 0;
        foreach (str_split($m[1]) as $letra) {
            $n = $n * 26 + (ord($letra) - 64);
        }

        return $n - 1;
    }

    /** @return list<string> */
    private static function textosCompartidos(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $r = new XMLReader;
        $r->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        $textos = [];
        $actual = null;
        $enFonetica = false;
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'si') {
                $actual = '';
            } elseif ($r->localName === 'rPh') {
                $enFonetica = $r->nodeType === XMLReader::ELEMENT && ! $r->isEmptyElement;
            } elseif (($r->nodeType === XMLReader::TEXT || $r->nodeType === XMLReader::SIGNIFICANT_WHITESPACE) && $actual !== null && ! $enFonetica) {
                $actual .= $r->value;
            } elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'si') {
                $textos[] = $actual;
                $actual = null;
            }
        }

        return $textos;
    }

    private static function primeraHoja(ZipArchive $zip): string
    {
        $libro = (string) $zip->getFromName('xl/workbook.xml');
        $rels = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
        if (preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $libro, $m)) {
            foreach (preg_split('/(?=<Relationship\b)/', $rels) as $rel) {
                if (str_contains($rel, 'Id="'.$m[1].'"') && preg_match('/\bTarget="([^"]+)"/', $rel, $t)) {
                    $destino = ltrim($t[1], '/');

                    return str_starts_with($destino, 'xl/') ? $destino : 'xl/'.$destino;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }
}
