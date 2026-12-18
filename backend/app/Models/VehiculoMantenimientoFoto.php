<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Foto de la unidad en el expediente de taller: placa visible, daño u otra; la sube el área al solicitar o el taller al recibir. */
class VehiculoMantenimientoFoto extends Model
{
    use Auditable;

    public const TIPOS = ['placa' => 'Placa visible', 'dano' => 'Daño', 'otra' => 'Otra'];

    public const MOMENTOS = ['solicitud' => 'Al solicitar', 'recepcion' => 'Al recibir'];

    /** Reglas de validación de una foto subida. */
    public const REGLA = ['image', 'mimes:jpg,jpeg,png,webp', 'max:15360'];

    /** Lado mayor con que se guarda (las fotos del celular pesan varios MB). */
    private const LADO_MAXIMO = 1600;

    protected $table = 'vehiculo_mantenimiento_fotos';

    protected $fillable = ['vehiculo_mantenimiento_id', 'tipo', 'momento', 'archivo_path', 'archivo_nombre', 'user_id'];

    protected $hidden = ['archivo_path'];

    public function mantenimiento()
    {
        return $this->belongsTo(VehiculoMantenimiento::class, 'vehiculo_mantenimiento_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Guarda la foto reducida a JPG (si GD puede leerla; si no, tal cual) y la agrega al expediente. */
    public static function guardar(VehiculoMantenimiento $m, UploadedFile $archivo, string $tipo, string $momento, ?int $userId): self
    {
        $base = "taller/{$m->id}/fotos/".now()->format('Ymd_His').'_'.$tipo.'_'.bin2hex(random_bytes(3));
        $contenido = self::reducir($archivo);
        $ruta = $contenido !== null ? "{$base}.jpg" : "{$base}.".strtolower($archivo->getClientOriginalExtension() ?: 'jpg');
        Storage::disk('local')->put($ruta, $contenido ?? file_get_contents($archivo->getRealPath()));

        return $m->fotos()->create([
            'tipo' => $tipo, 'momento' => $momento, 'archivo_path' => $ruta,
            'archivo_nombre' => mb_substr($archivo->getClientOriginalName(), 0, 250), 'user_id' => $userId,
        ]);
    }

    /** JPG con el lado mayor en LADO_MAXIMO y la orientación de la cámara aplicada; null si GD no puede leerla. */
    private static function reducir(UploadedFile $archivo): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $img = @imagecreatefromstring((string) file_get_contents($archivo->getRealPath()));
        if (! $img) {
            return null;
        }
        // Fotos del celular: la orientación viene en EXIF, no en los pixeles.
        $orientacion = function_exists('exif_read_data') ? (@exif_read_data($archivo->getRealPath())['Orientation'] ?? 1) : 1;
        $giro = [3 => 180, 6 => -90, 8 => 90][$orientacion] ?? 0;
        if ($giro) {
            $img = imagerotate($img, $giro, 0) ?: $img;
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        $escala = min(1, self::LADO_MAXIMO / max($w, $h));
        if ($escala < 1) {
            $img = imagescale($img, (int) round($w * $escala), (int) round($h * $escala)) ?: $img;
        }
        ob_start();
        imagejpeg($img, null, 82);

        return ob_get_clean() ?: null;
    }

    /** Data URI para incrustarla en un PDF (dompdf). */
    public function dataUri(): ?string
    {
        $disco = Storage::disk('local');
        if (! $disco->exists($this->archivo_path)) {
            return null;
        }
        $ext = strtolower(pathinfo($this->archivo_path, PATHINFO_EXTENSION));
        $mime = ['png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode($disco->get($this->archivo_path));
    }
}
