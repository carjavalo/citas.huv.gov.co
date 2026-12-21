<?php

/*
|--------------------------------------------------------------------------
| Almacenamiento de los archivos que adjuntan los usuarios
|--------------------------------------------------------------------------
|
| Los archivos NUEVOS (documentos de las solicitudes de cita, certificados de
| citación, campañas y obstetricia) se guardan en Amazon S3, en el disco "s3"
| de config/filesystems.php (bucket AWS_BUCKET, carpeta AWS_ROOT).
|
| Los archivos ANTERIORES siguen en el disco del servidor y se siguen
| consultando desde allí: en la base de datos los de S3 llevan el prefijo
| "s3:" y los del disco no. Ver App\Support\Archivos y ALMACENAMIENTO_S3.md.
|
*/

return [

    // 's3' (normal) o 'local' (solo para una emergencia: si S3 no está disponible,
    // los archivos nuevos vuelven a guardarse en el disco del servidor).
    'disco_nuevos' => env('ARCHIVOS_DISCO', 's3'),

    // Si S3 falla al guardar un archivo (sin conexión, llaves, permisos...), se guarda en el
    // disco del servidor, en la carpeta de antes, para que el usuario no pierda su solicitud.
    // La causa queda en storage/logs/laravel.log. false = mostrar el error y no guardar nada.
    'respaldo_local' => env('ARCHIVOS_RESPALDO_LOCAL', true),

    // Minutos de validez de los enlaces temporales de S3 con que se muestran
    // las imágenes, videos y PDF de las campañas.
    'minutos_url_temporal' => (int) env('ARCHIVOS_MINUTOS_URL', 60),

    // Desde este tamaño (MB) el archivo se sube a S3 por partes.
    'mb_subida_por_partes' => (int) env('ARCHIVOS_MB_POR_PARTES', 64),

];
