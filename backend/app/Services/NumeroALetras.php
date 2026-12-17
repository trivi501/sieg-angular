<?php

namespace App\Services;

/** Importe en letra para documentos oficiales: 12,345.60 → "DOCE MIL TRESCIENTOS CUARENTA Y CINCO PESOS 60/100 M.N." */
class NumeroALetras
{
    private const UNIDADES = ['', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ',
        'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISÉIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE', 'VEINTE',
        'VEINTIÚN', 'VEINTIDÓS', 'VEINTITRÉS', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISÉIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE'];

    private const DECENAS = ['', '', '', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA'];

    private const CENTENAS = ['', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS', 'SEISCIENTOS',
        'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS'];

    public static function pesos(float $importe): string
    {
        $importe = round($importe, 2);
        $entero = (int) floor($importe);
        $centavos = (int) round(($importe - $entero) * 100);
        $letras = $entero === 0 ? 'CERO' : self::entero($entero);
        // "UN MILLÓN DE PESOS", "DOS MILLONES DE PESOS"
        $de = $entero > 0 && $entero % 1000000 === 0 ? ' DE' : '';
        $moneda = $entero === 1 ? 'PESO' : 'PESOS';

        return trim("{$letras}{$de} {$moneda}").sprintf(' %02d/100 M.N.', $centavos);
    }

    private static function entero(int $n): string
    {
        if ($n >= 1000000) {
            $millones = intdiv($n, 1000000);
            $resto = $n % 1000000;

            return trim(($millones === 1 ? 'UN MILLÓN' : self::entero($millones).' MILLONES').($resto ? ' '.self::entero($resto) : ''));
        }
        if ($n >= 1000) {
            $miles = intdiv($n, 1000);
            $resto = $n % 1000;

            return trim(($miles === 1 ? 'MIL' : self::centenas($miles).' MIL').($resto ? ' '.self::centenas($resto) : ''));
        }

        return self::centenas($n);
    }

    private static function centenas(int $n): string
    {
        if ($n === 100) {
            return 'CIEN';
        }
        $c = intdiv($n, 100);
        $resto = $n % 100;

        return trim(self::CENTENAS[$c].' '.self::decenas($resto));
    }

    private static function decenas(int $n): string
    {
        if ($n < 30) {
            return self::UNIDADES[$n];
        }
        $d = intdiv($n, 10);
        $u = $n % 10;

        return self::DECENAS[$d].($u ? ' Y '.self::UNIDADES[$u] : '');
    }
}
