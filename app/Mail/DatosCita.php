<?php

namespace App\Mail;

use App\Support\Archivos;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Notificación de cita agendada.
 *
 * Se envía en cola: el envío por SMTP con los PDF adjuntos tardaba varios
 * segundos dentro de la petición de Livewire y, si el servidor cortaba la
 * petición por timeout, la solicitud quedaba atascada en estado 'Procesando'.
 *
 * IMPORTANTE: $adjuntos son RUTAS de archivos ya guardados, no objetos de subida.
 * Un TemporaryUploadedFile de Livewire no sobrevive a la serialización del job
 * (y el archivo temporal se borra), por eso el componente guarda primero los
 * archivos y pasa las rutas ya definitivas: ['ruta' => ..., 'nombre' => ...]
 * con la ruta tal como queda en la base de datos ("s3:..." si está en Amazon S3
 * o relativa a public/). También se aceptan rutas absolutas (correos que ya
 * estaban en cola antes del cambio a S3).
 */
class DatosCita extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Reintentos antes de darse por vencido (SMTP puede fallar puntualmente). */
    public $tries = 3;

    /** Segundos de espera entre reintentos. */
    public $backoff = 60;

    public $fecha, $hora, $ubicacion, $reserva, $paciente, $mensaje;

    /** @var array Archivos a adjuntar: ['ruta' => ..., 'nombre' => ...] o rutas absolutas. */
    public $adjuntos;

    /**
     * @param  array  $adjuntos  Archivos ya almacenados (ver la descripción de la clase).
     */
    public function __construct($fecha, $hora, $ubicacion, array $adjuntos, $reserva, $paciente, $mensaje)
    {
        $this->fecha     = $fecha;
        $this->hora      = $hora;
        $this->ubicacion = $ubicacion;
        $this->adjuntos  = array_values($adjuntos);
        $this->reserva   = $reserva;
        $this->paciente  = $paciente;
        $this->mensaje   = $mensaje;
    }

    public function build()
    {
        $this->subject('Los datos de su cita programada son:')
            ->markdown('emails.datoscita');

        foreach ($this->adjuntos as $adjunto) {
            // Solo se adjunta lo que exista realmente (en S3 o en el disco).
            if (is_array($adjunto)) {
                Archivos::adjuntar($this, $adjunto['ruta'] ?? null, $adjunto['nombre'] ?? null);
            } else {
                Archivos::adjuntar($this, $adjunto);
            }
        }

        return $this;
    }
}
