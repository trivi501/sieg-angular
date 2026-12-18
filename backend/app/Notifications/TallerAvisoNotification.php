<?php

namespace App\Notifications;

use App\Models\VehiculoMantenimiento;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso del taller vehicular al área que tiene el vehículo en resguardo: solicitud aprobada (con el día para llevarlo),
 * no procede (con el motivo), falla encontrada en una revisión o avance de su requisición, orden de compra y CLC.
 */
class TallerAvisoNotification extends Notification
{
    use Queueable;

    /** @param  list<string>  $lineas  detalle del aviso, una idea por línea */
    public function __construct(public VehiculoMantenimiento $mantenimiento, public string $asunto, public array $lineas = []) {}

    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $correo = (new MailMessage)
            ->subject("Taller vehicular · {$this->asunto}")
            ->greeting($this->asunto)
            ->line("Expediente {$this->mantenimiento->folio_completo} · {$this->mantenimiento->textoVehiculo()}");
        foreach ($this->lineas as $linea) {
            $correo->line($linea);
        }

        return $correo->action('Ver expediente', config('app.frontend_url').$this->url());
    }

    public function toArray(object $notifiable): array
    {
        return [
            'mantenimiento_id' => $this->mantenimiento->id,
            'url' => $this->url(),
            'message' => "Taller · {$this->mantenimiento->folio_completo}: {$this->asunto}".($this->lineas ? ' — '.implode(' · ', $this->lineas) : ''),
        ];
    }

    private function url(): string
    {
        return "/vehiculos/mantenimientos/{$this->mantenimiento->id}/expediente";
    }
}
