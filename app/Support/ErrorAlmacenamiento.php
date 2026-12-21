<?php

namespace App\Support;

use RuntimeException;

/**
 * No se pudo guardar un archivo adjunto (en S3 o en el disco). El detalle técnico
 * (código de AWS, causa) queda en storage/logs/laravel.log.
 */
class ErrorAlmacenamiento extends RuntimeException
{
}
