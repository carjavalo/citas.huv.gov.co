<?php

namespace App\Mail;

use App\Support\Archivos;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Reenvía el certificado de citación ya generado para una solicitud.
 *
 * A diferencia de DatosCita, no reconstruye la fecha ni la hora (esos datos no
 * se almacenan en la base de datos): adjunta el certificado original, que es
 * donde el paciente encuentra los datos de la cita.
 */
class ReenvioCitacion extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Reintentos ante un fallo puntual de SMTP. */
    public $tries = 3;

    /** Segundos entre reintentos. */
    public $backoff = 60;

    public $paciente, $servicio, $mensaje;

    /**
     * @var string Ruta del certificado tal como está en la base de datos: "s3:..." si está
     *             en Amazon S3 o relativa a public/. También se acepta una ruta absoluta
     *             (correos que ya estaban en cola antes del cambio a S3).
     */
    public $rutaCertificado;

    public function __construct($paciente, $servicio, $rutaCertificado, $mensaje = null)
    {
        $this->paciente        = $paciente;
        $this->servicio        = $servicio;
        $this->rutaCertificado = $rutaCertificado;
        $this->mensaje         = $mensaje;
    }

    public function build()
    {
        $this->subject('Reenvío: los datos de su cita programada')
            ->markdown('emails.reenvio-citacion');

        Archivos::adjuntar($this, $this->rutaCertificado, Archivos::nombreVisible($this->rutaCertificado));

        return $this;
    }
}
