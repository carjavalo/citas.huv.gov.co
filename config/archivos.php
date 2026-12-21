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

    // false (normal): los archivos nuevos van SOLO a S3. Si S3 falla, no se guarda nada en el
    // disco del servidor: el usuario ve el error con un código y reintenta (la causa queda en
    // storage/logs/laravel.log). true (solo emergencia): si S3 falla, el archivo se guarda en
    // el disco del servidor, en la carpeta de antes.
    'respaldo_local' => env('ARCHIVOS_RESPALDO_LOCAL', false),

    // Documentos de las solicitudes (/documento/ver/...): true = el aplicativo verifica el
    // permiso y redirige a un enlace temporal de S3, y el navegador abre el documento
    // directamente desde Amazon. false = el servidor lo descarga de S3 y lo transmite.
    'ver_directo_s3' => env('ARCHIVOS_VER_DIRECTO_S3', true),

    // Minutos de validez de ese enlace temporal. Si vence, se vuelve a pulsar "Ver".
    'minutos_url_documentos' => (int) env('ARCHIVOS_MINUTOS_URL_DOCUMENTOS', 15),

    // Minutos de validez de los enlaces temporales de S3 con que se muestran
    // las imágenes, videos y PDF de las campañas.
    'minutos_url_temporal' => (int) env('ARCHIVOS_MINUTOS_URL', 60),

    // Desde este tamaño (MB) el archivo se sube a S3 por partes.
    'mb_subida_por_partes' => (int) env('ARCHIVOS_MB_POR_PARTES', 64),

];
