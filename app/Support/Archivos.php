<?php

namespace App\Support;

use Aws\S3\Exception\S3Exception;
use Aws\S3\MultipartUploader;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\AwsS3v3\AwsS3Adapter;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Almacenamiento de los archivos que adjuntan los usuarios.
 *
 * - Archivos NUEVOS: Amazon S3 (disco "s3", carpeta AWS_ROOT del bucket). En la base de datos
 *   se guardan con el prefijo "s3:", p. ej.
 *   "s3:solicitudes/1144000111/solicitud_8812/HC_historia.pdf".
 * - Archivos ANTERIORES: siguen en el disco del servidor con su ruta de siempre, sin prefijo,
 *   p. ej. "Documentos/usuario58316/solicitud_3/HC_historia.pdf", y se siguen consultando allí.
 *
 * Todo lo que guarda, muestra, adjunta a un correo o borra un archivo pasa por esta clase,
 * que decide por el prefijo dónde está cada uno.
 *
 * Organización en S3 (dentro de AWS_ROOT):
 *   solicitudes/{documento del paciente}/solicitud_{id}/   documentos y certificados de una solicitud de cita
 *   obstetricia/{documento de quien sube}/solicitud_{id}/  documentos de una solicitud de obstetricia
 *   obstetricia/{documento de quien sube}/telemedicina/     respuestas de telemedicina
 *   campanas/{documento de quien sube}/{imagenes|videos|pdfs}/
 * Cada objeto lleva además metadatos (x-amz-meta-*) con el id y el documento de quien lo subió,
 * la solicitud a la que pertenece, el tipo de documento y el nombre original del archivo.
 */
class Archivos
{
    public const PREFIJO_S3 = 's3:';

    public const DISCO_S3 = 's3';

    /** Tipos que el navegador puede mostrar sin riesgo; cualquier otro se entrega como descarga. */
    private const TIPOS_EN_LINEA = [
        'application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp',
        'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime', 'audio/mpeg', 'audio/ogg',
        'audio/wav', 'audio/webm', 'text/plain',
    ];

    /** ¿Los archivos nuevos se guardan en S3? (ARCHIVOS_DISCO=s3, el valor normal) */
    public static function usaS3(): bool
    {
        return strtolower((string) config('archivos.disco_nuevos', 's3')) === 's3';
    }

    /** ¿La ruta guardada en la base de datos es de un archivo en S3? */
    public static function esS3($ruta): bool
    {
        return is_string($ruta) && strncmp($ruta, self::PREFIJO_S3, strlen(self::PREFIJO_S3)) === 0;
    }

    /** Clave del objeto dentro de la carpeta AWS_ROOT (la ruta sin el prefijo "s3:"). */
    public static function claveS3(string $ruta): string
    {
        return ltrim(self::esS3($ruta) ? substr($ruta, strlen(self::PREFIJO_S3)) : $ruta, '/');
    }

    /**
     * Carpeta que identifica a un usuario en S3: su número de documento
     * (solo letras, números y guion). Si no lo tiene, "usuario-{id}".
     */
    public static function carpetaUsuario($usuario): string
    {
        // Máximo 30 caracteres: las rutas se guardan en columnas de 191.
        $documento = substr(preg_replace('/[^A-Za-z0-9-]/', '', (string) optional($usuario)->ndocumento), 0, 30);

        return $documento !== '' ? $documento : 'usuario-' . (int) optional($usuario)->id;
    }

    /**
     * Nombre de archivo apto para S3: sin tildes ni espacios, máximo $maximo caracteres
     * más la extensión. El nombre original queda en los metadatos del objeto.
     */
    public static function nombreSeguro(string $original, int $maximo = 80): string
    {
        $extension = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) pathinfo($original, PATHINFO_EXTENSION)));
        $base = Str::ascii((string) pathinfo($original, PATHINFO_FILENAME));
        $base = trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $base), '._-');
        $base = substr($base !== '' ? $base : 'archivo', 0, $maximo);

        return $extension !== '' ? $base . '.' . substr($extension, 0, 10) : $base;
    }

    /** Metadatos de trazabilidad: quién subió el archivo y cuándo. */
    public static function metadatosDe($usuario, array $extra = []): array
    {
        return array_merge([
            'subido-por-id'        => (string) optional($usuario)->id,
            'subido-por-documento' => (string) optional($usuario)->ndocumento,
            'subido-el'            => now()->toIso8601String(),
        ], $extra);
    }

    /**
     * Guarda un archivo subido y devuelve la ruta que se debe guardar en la base de datos.
     *
     * Con ARCHIVOS_DISCO=s3 lo sube a S3 en "$carpeta/$nombre" y devuelve "s3:$carpeta/$nombre".
     * Con ARCHIVOS_DISCO=local lo guarda como antes en $discoLocal, en $carpetaLocal (o $carpeta).
     *
     * Por defecto los archivos nuevos van SOLO a S3: si S3 falla se lanza ErrorAlmacenamiento.
     * Respaldo de emergencia (ARCHIVOS_RESPALDO_LOCAL=true): si S3 falla, el archivo se guarda
     * en el disco como con ARCHIVOS_DISCO=local. La causa queda en el log ("S3 falló: el archivo
     * se guardó en el disco del servidor") y, durante un minuto, los siguientes archivos van
     * directo al disco sin volver a esperar a S3.
     *
     * @throws ErrorAlmacenamiento si no se pudo guardar: quien llama no debe registrar la ruta.
     */
    public static function guardar(
        UploadedFile $archivo,
        string $carpeta,
        string $nombre,
        array $metadatos = [],
        string $discoLocal = 'upload',
        ?string $carpetaLocal = null
    ): string {
        if (!self::usaS3()) {
            return self::guardarEnDisco($archivo, $carpetaLocal ?? $carpeta, $nombre, $discoLocal);
        }

        $respaldo = self::respaldoLocalActivo();
        $falloReciente = $respaldo ? self::falloRecienteDeS3() : null;
        if ($falloReciente === null) {
            try {
                return self::guardarEnS3($archivo, $carpeta, $nombre, $metadatos);
            } catch (ErrorAlmacenamiento $e) {
                if (!$respaldo) {
                    throw $e;
                }
                self::recordarFalloDeS3($e);
                $falloReciente = $e;
            }
        }

        try {
            $ruta = self::guardarEnDisco($archivo, $carpetaLocal ?? $carpeta, $nombre, $discoLocal);
        } catch (\Throwable $errorDisco) {
            Log::error('Tampoco se pudo guardar el archivo en el disco del servidor', [
                'archivo' => $nombre,
                'disco'   => $discoLocal,
                'error'   => $errorDisco->getMessage(),
            ]);
            throw $falloReciente;
        }

        Log::warning('S3 falló: el archivo se guardó en el disco del servidor', [
            'ruta'  => $ruta,
            'disco' => $discoLocal,
            'causa' => self::describirError($falloReciente),
        ]);

        return $ruta;
    }

    /** ¿Si S3 falla se guarda en el disco del servidor? (ARCHIVOS_RESPALDO_LOCAL, por defecto no) */
    public static function respaldoLocalActivo(): bool
    {
        return filter_var(config('archivos.respaldo_local', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** Guarda en el disco del servidor, como antes de S3. Devuelve la ruta relativa al disco. */
    private static function guardarEnDisco(UploadedFile $archivo, string $carpeta, string $nombre, string $disco): string
    {
        $carpeta = trim($carpeta, '/');
        if ($archivo->storeAs($carpeta, $nombre, $disco) === false) {
            throw new ErrorAlmacenamiento("No se pudo guardar el archivo {$nombre} en el disco {$disco}.");
        }

        return $carpeta . '/' . $nombre;
    }

    /**
     * Último fallo de S3 si ocurrió hace menos de un minuto en este proceso. Evita que cada
     * archivo de una misma solicitud espere de nuevo a que S3 responda (p. ej. 15 s de espera
     * por archivo cuando no hay conexión), lo que podía agotar el tiempo máximo de PHP.
     */
    private static function falloRecienteDeS3(): ?ErrorAlmacenamiento
    {
        if (!app()->bound('archivos.fallo_s3')) {
            return null;
        }
        $fallo = app('archivos.fallo_s3');

        return microtime(true) < $fallo['hasta'] ? $fallo['error'] : null;
    }

    private static function recordarFalloDeS3(ErrorAlmacenamiento $error): void
    {
        app()->instance('archivos.fallo_s3', ['hasta' => microtime(true) + 60, 'error' => $error]);
    }

    /** Sube el archivo a S3 y devuelve "s3:$carpeta/$nombre". */
    private static function guardarEnS3(UploadedFile $archivo, string $carpeta, string $nombre, array $metadatos): string
    {
        $carpeta = trim($carpeta, '/');
        $clave = $carpeta . '/' . $nombre;
        try {
            $tipo = $archivo->getMimeType() ?: $archivo->getClientMimeType();
        } catch (\Throwable $e) {
            $tipo = $archivo->getClientMimeType();
        }
        $tipo = $tipo ?: 'application/octet-stream';
        $metadatos = self::limpiarMetadatos($metadatos + ['nombre-original' => $archivo->getClientOriginalName()]);

        try {
            $adaptador = self::adaptadorS3();
        } catch (\Throwable $e) {
            // P. ej. el servidor no tiene instalado el paquete de S3 (composer install).
            Log::error('S3 no está disponible en este servidor', self::describirError($e) + ['clave' => $clave]);
            throw new ErrorAlmacenamiento('S3 no está disponible: ' . self::describirError($e)['codigo'], 0, $e);
        }
        if ($adaptador === null) {
            // Disco de pruebas (Storage::fake) u otro controlador distinto de S3.
            try {
                $guardado = Storage::disk(self::DISCO_S3)->putFileAs($carpeta, $archivo, $nombre);
            } catch (\Throwable $e) {
                throw new ErrorAlmacenamiento("No se pudo guardar el archivo {$clave} en S3: " . self::describirError($e)['codigo'], 0, $e);
            }
            if ($guardado === false) {
                throw new ErrorAlmacenamiento("No se pudo guardar el archivo {$clave} en S3.");
            }

            return self::PREFIJO_S3 . $clave;
        }

        // Se sube con el SDK de AWS y no con putFileAs(): el adaptador de Flysystem 1 envía
        // siempre un ACL, y los buckets con los ACL desactivados (el valor por defecto de AWS
        // desde 2023) rechazan esas subidas. Sin ACL el objeto queda privado.
        $cuerpo = self::abrirParaLeer($archivo);
        if (!is_resource($cuerpo)) {
            Log::error('No se pudo leer el archivo temporal de una subida', [
                'clave' => $clave,
                'ruta'  => $archivo->getRealPath(),
                'disco_temporal_livewire' => config('livewire.temporary_file_upload.disk'),
            ]);
            throw new ErrorAlmacenamiento("No se pudo leer el archivo temporal de {$nombre}.");
        }

        $parametros = ['ContentType' => $tipo, 'Metadata' => $metadatos];
        $destino = ['Bucket' => $adaptador->getBucket(), 'Key' => $adaptador->applyPathPrefix($clave)];

        try {
            if ((int) $archivo->getSize() >= max(5, (int) config('archivos.mb_subida_por_partes', 64)) * 1048576) {
                (new MultipartUploader($adaptador->getClient(), $cuerpo, [
                    'bucket' => $destino['Bucket'],
                    'key'    => $destino['Key'],
                    'params' => $parametros,
                ]))->upload();
            } else {
                $adaptador->getClient()->putObject($destino + $parametros + ['Body' => $cuerpo]);
            }
        } catch (\Throwable $e) {
            Log::error('No se pudo subir un archivo a S3', self::describirError($e) + [
                'clave'  => $clave,
                'bucket' => $destino['Bucket'],
                'region' => config('filesystems.disks.s3.region'),
            ]);
            throw new ErrorAlmacenamiento("No se pudo guardar el archivo {$nombre} en S3: " . self::describirError($e)['codigo'], 0, $e);
        } finally {
            if (is_resource($cuerpo)) {
                fclose($cuerpo);
            }
        }

        return self::PREFIJO_S3 . $clave;
    }

    /** ¿Existe el archivo? Los de S3 se consultan allá; los demás en $discoLocal. */
    public static function existe($ruta, string $discoLocal = 'upload'): bool
    {
        if (!is_string($ruta) || $ruta === '') {
            return false;
        }

        try {
            return self::esS3($ruta)
                ? Storage::disk(self::DISCO_S3)->exists(self::claveS3($ruta))
                : Storage::disk($discoLocal)->exists($ruta);
        } catch (\Throwable $e) {
            Log::warning('No se pudo verificar un archivo', ['ruta' => $ruta, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Borra un archivo (de S3 o del disco). Un fallo se registra en el log y no se propaga. */
    public static function eliminar($ruta, string $discoLocal = 'upload'): bool
    {
        if (!is_string($ruta) || $ruta === '') {
            return false;
        }

        try {
            return self::esS3($ruta)
                ? Storage::disk(self::DISCO_S3)->delete(self::claveS3($ruta))
                : Storage::disk($discoLocal)->delete($ruta);
        } catch (\Throwable $e) {
            Log::warning('No se pudo borrar un archivo', ['ruta' => $ruta, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Borra los archivos de una solicitud de cita antes de eliminarla.
     *
     * - S3: la carpeta solicitudes/{documento}/solicitud_{id}, que es exclusiva de esa solicitud
     *   (incluye los adjuntos extra del certificado), y cada archivo que la solicitud referencia.
     * - Disco: la carpeta Documentos/usuario{pacid}/solicitud_{id}, como se hacía antes.
     */
    public static function eliminarDeSolicitud($solicitud): void
    {
        $campos = ['pachis', 'pacordmed', 'pacdocid', 'pacauto', 'soporte_patologia', 'certfdo_cita'];
        $carpetasS3 = [];

        foreach ($campos as $campo) {
            $ruta = $solicitud->{$campo} ?? null;
            if (!self::esS3($ruta)) {
                continue;
            }
            self::eliminar($ruta);

            $carpeta = dirname(self::claveS3($ruta));
            // Solo se borra la carpeta si es la de ESTA solicitud.
            if (preg_match('#^solicitudes/[^/]+/solicitud_' . (int) $solicitud->id . '$#', $carpeta)) {
                $carpetasS3[$carpeta] = true;
            }
        }

        foreach (array_keys($carpetasS3) as $carpeta) {
            try {
                Storage::disk(self::DISCO_S3)->deleteDirectory($carpeta);
            } catch (\Throwable $e) {
                Log::warning('No se pudo borrar una carpeta de S3', ['carpeta' => $carpeta, 'error' => $e->getMessage()]);
            }
        }

        $carpetaLocal = 'Documentos/usuario' . $solicitud->pacid . '/solicitud_' . $solicitud->id;
        if (Storage::disk('upload')->exists($carpetaLocal)) {
            Storage::disk('upload')->deleteDirectory($carpetaLocal);
        }
    }

    /**
     * Abre un archivo de S3 en el navegador. Quien llama ya verificó el permiso.
     *
     * Con ARCHIVOS_VER_DIRECTO_S3=true (por defecto) redirige a un enlace temporal firmado de
     * S3: el navegador descarga el documento directamente de Amazon, no a través del
     * servidor. El enlace vence en ARCHIVOS_MINUTOS_URL_DOCUMENTOS minutos; el bucket sigue
     * privado y la ruta del aplicativo (/documento/ver/...) es la que se comparte.
     * Con false, el servidor descarga el archivo de S3 y lo transmite (respuesta()).
     *
     * @param string $disposicion 'inline' para verlo en el navegador o 'attachment' para descargarlo
     */
    public static function abrir(string $ruta, string $disposicion = 'inline')
    {
        $adaptador = filter_var(config('archivos.ver_directo_s3', true), FILTER_VALIDATE_BOOLEAN)
            ? self::adaptadorS3()
            : null;
        if ($adaptador === null) {
            // Transmitido por el servidor (o disco de pruebas, que no firma enlaces).
            return self::respuesta($ruta, $disposicion);
        }

        $clave = self::claveS3($ruta);
        $cliente = $adaptador->getClient();
        $destino = ['Bucket' => $adaptador->getBucket(), 'Key' => $adaptador->applyPathPrefix($clave)];

        // Se consulta el objeto antes de firmar: si no existe se responde 404 aquí (y no con el
        // XML de error de Amazon), y se obtienen su tipo y su nombre original.
        try {
            $objeto = $cliente->headObject($destino);
        } catch (\Aws\Exception\AwsException $e) {
            if ($e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true)) {
                abort(404, 'Documento no encontrado');
            }
            Log::error('No se pudo consultar un archivo de S3', self::describirError($e) + ['clave' => $clave]);
            abort(503, 'No fue posible consultar el documento en este momento. Intente de nuevo.');
        }

        $tipo = $objeto['ContentType'] ?: 'application/octet-stream';
        $nombre = self::nombreOriginal($objeto['Metadata'] ?? [], $clave);
        $minutos = max(1, (int) config('archivos.minutos_url_documentos', 15));

        // S3 devuelve el archivo con estas cabeceras: mismo tipo, nombre y política de caché
        // que cuando lo transmitía el servidor.
        $comando = $cliente->getCommand('GetObject', $destino + [
            'ResponseContentType'        => $tipo,
            'ResponseContentDisposition' => HeaderUtils::makeDisposition(
                self::disposicionPara($tipo, $disposicion),
                $nombre,
                self::nombreSeguro($nombre)
            ),
            'ResponseCacheControl'       => 'private, no-store',
        ]);
        $url = (string) $cliente->createPresignedRequest($comando, '+' . $minutos . ' minutes')->getUri();

        return redirect()->away($url, 302, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Respuesta HTTP con un archivo de S3 (lo transmite el servidor: el bucket sigue privado
     * y la dirección del documento no sale del aplicativo).
     *
     * @param string $disposicion 'inline' para verlo en el navegador o 'attachment' para descargarlo
     */
    public static function respuesta(string $ruta, string $disposicion = 'inline')
    {
        $clave = self::claveS3($ruta);
        $adaptador = self::adaptadorS3();

        if ($adaptador === null) {
            $disco = Storage::disk(self::DISCO_S3);
            if (!$disco->exists($clave)) {
                abort(404, 'Documento no encontrado');
            }
            $tipo = $disco->mimeType($clave) ?: 'application/octet-stream';

            return $disco->response($clave, basename($clave), [
                'Content-Type'           => $tipo,
                'Cache-Control'          => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ], self::disposicionPara($tipo, $disposicion));
        }

        try {
            $objeto = $adaptador->getClient()->getObject([
                'Bucket' => $adaptador->getBucket(),
                'Key'    => $adaptador->applyPathPrefix($clave),
                '@http'  => ['stream' => true],
            ]);
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true)) {
                abort(404, 'Documento no encontrado');
            }
            Log::error('No se pudo leer un archivo de S3', ['clave' => $clave, 'error' => $e->getMessage()]);
            abort(503, 'No fue posible consultar el documento en este momento. Intente de nuevo.');
        }

        $tipo = $objeto['ContentType'] ?: 'application/octet-stream';
        $nombre = self::nombreOriginal($objeto['Metadata'] ?? [], $clave);
        $cabeceras = [
            'Content-Type'           => $tipo,
            'Content-Disposition'    => HeaderUtils::makeDisposition(
                self::disposicionPara($tipo, $disposicion),
                $nombre,
                self::nombreSeguro($nombre)
            ),
            'Cache-Control'          => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (isset($objeto['ContentLength'])) {
            $cabeceras['Content-Length'] = (string) $objeto['ContentLength'];
        }

        $cuerpo = $objeto['Body'];

        return response()->stream(function () use ($cuerpo) {
            while (!$cuerpo->eof()) {
                echo $cuerpo->read(262144);
                flush();
            }
        }, 200, $cabeceras);
    }

    /** Enlace temporal (firmado) a un archivo de S3, válido ARCHIVOS_MINUTOS_URL minutos. */
    public static function urlTemporal(string $ruta, ?int $minutos = null): string
    {
        $minutos = $minutos ?: max(1, (int) config('archivos.minutos_url_temporal', 60));

        return Storage::disk(self::DISCO_S3)->temporaryUrl(self::claveS3($ruta), now()->addMinutes($minutos));
    }

    /**
     * Adjunta un archivo a un correo. Acepta rutas de S3 ("s3:..."), rutas relativas a
     * $discoLocal y, por compatibilidad con correos que ya estaban en cola, rutas absolutas.
     *
     * @return bool false si el archivo no existe (el correo se envía sin él).
     */
    public static function adjuntar(Mailable $correo, $ruta, ?string $nombre = null, string $discoLocal = 'upload'): bool
    {
        if (!is_string($ruta) || $ruta === '') {
            return false;
        }

        if (self::esS3($ruta)) {
            $clave = self::claveS3($ruta);
            if (!self::existe($ruta)) {
                Log::warning('Adjunto de correo no encontrado en S3', ['clave' => $clave]);

                return false;
            }
            $correo->attachFromStorageDisk(self::DISCO_S3, $clave, $nombre ?: self::nombreVisible($ruta));

            return true;
        }

        $absoluta = self::esRutaAbsoluta($ruta) ? $ruta : Storage::disk($discoLocal)->path($ruta);
        if (!is_file($absoluta)) {
            Log::warning('Adjunto de correo no encontrado en el disco', ['ruta' => $absoluta]);

            return false;
        }
        $correo->attach($absoluta, $nombre ? ['as' => $nombre] : []);

        return true;
    }

    /** Nombre del archivo para mostrar o adjuntar (sin los prefijos internos CERT_/ADJn_). */
    public static function nombreVisible($ruta): string
    {
        $nombre = basename(str_replace('\\', '/', (string) $ruta));

        return self::esS3($ruta) ? preg_replace('/^(CERT|ADJ\d+)_/', '', $nombre) : $nombre;
    }

    /**
     * Resume un error de S3 para el log y para el comando archivos:probar-s3:
     * código de AWS (AccessDenied, InvalidAccessKeyId...) o uno propio para fallas de red.
     */
    public static function describirError(\Throwable $error): array
    {
        $aws = null;
        $original = $error;
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            $original = $e; // la causa más interna
            if ($e instanceof \Aws\Exception\AwsException || $e instanceof \Aws\Exception\CredentialsException) {
                $aws = $e;
                break;
            }
        }
        $base = $aws ?: $original;
        $mensaje = $base->getMessage();
        $codigo = null;
        $http = null;
        $regionBucket = null;

        if ($aws instanceof \Aws\Exception\AwsException) {
            $codigo = $aws->getAwsErrorCode();
            $http = $aws->getStatusCode();
            $mensaje = $aws->getAwsErrorMessage() ?: $mensaje;
            if ($aws->getResponse()) {
                $regionBucket = $aws->getResponse()->getHeaderLine('x-amz-bucket-region') ?: null;
            }
        } elseif ($aws instanceof \Aws\Exception\CredentialsException) {
            $codigo = 'SIN_CREDENCIALES';
        }

        if (!$codigo) {
            if (preg_match('/Class "?\\\\?(League\\\\Flysystem\\\\AwsS3v3|Aws\\\\)[^"]*"? not found/i', $mensaje)) {
                $codigo = 'FALTA_PAQUETE_S3';
            } elseif (preg_match('/cURL error 60|SSL certificate|certificate verify|unable to get local issuer/i', $mensaje)) {
                $codigo = 'CERTIFICADO_SSL';
            } elseif (preg_match('/cURL error (6|7|28|35|52|56)\b|Could not resolve|timed out|Connection refused/i', $mensaje)) {
                $codigo = 'SIN_CONEXION';
            } else {
                $codigo = class_basename($base);
            }
        }

        return array_filter([
            'codigo'        => $codigo,
            'http'          => $http,
            'region_bucket' => $regionBucket,
            'mensaje'       => mb_substr((string) $mensaje, 0, 500),
        ], function ($valor) {
            return $valor !== null && $valor !== '';
        });
    }

    /** Qué revisar según el código que devuelve describirError(). */
    public static function pistaPara(string $codigo): string
    {
        $pistas = [
            'AccessDenied'                 => 'El usuario de AWS no tiene permiso (s3:PutObject, s3:GetObject, s3:DeleteObject, s3:ListBucket) sobre la carpeta AWS_ROOT, o la política del bucket exige otra condición (p. ej. cifrado).',
            'AllAccessDisabled'            => 'El acceso al bucket está deshabilitado.',
            'InvalidAccessKeyId'           => 'AWS_ACCESS_KEY_ID no existe o está desactivada.',
            'SignatureDoesNotMatch'        => 'AWS_SECRET_ACCESS_KEY no corresponde a la llave (revise espacios o comillas en el .env).',
            'NoSuchBucket'                 => 'No existe un bucket con el nombre de AWS_BUCKET.',
            'PermanentRedirect'            => 'AWS_DEFAULT_REGION no es la región del bucket.',
            'PermanentRedirectException'   => 'AWS_DEFAULT_REGION no es la región del bucket.',
            'AuthorizationHeaderMalformed' => 'AWS_DEFAULT_REGION no es la región del bucket.',
            'RequestTimeTooSkewed'         => 'La hora del servidor está desfasada: sincronícela (NTP).',
            'CERTIFICADO_SSL'              => 'El PHP del servidor no tiene certificados raíz. Configure curl.cainfo y openssl.cafile en el php.ini que usa el sitio web, o ponga en el .env AWS_CA_BUNDLE=ruta\\a\\cacert.pem.',
            'SIN_CONEXION'                 => 'El servidor no logra conectarse a Amazon: revise DNS y firewall (salida HTTPS, puerto 443, a *.amazonaws.com). Si sale a internet por un proxy, póngalo en el .env: AWS_PROXY=http://servidor:puerto',
            'FALTA_PAQUETE_S3'             => 'El servidor no tiene instalado el paquete de S3 (league/flysystem-aws-s3-v3 y aws/aws-sdk-php, que necesita PHP 8.1 o superior). En la carpeta del proyecto ejecute: composer install --no-dev --optimize-autoloader',
            'SIN_CREDENCIALES'             => 'Faltan AWS_ACCESS_KEY_ID y AWS_SECRET_ACCESS_KEY, o la configuración está en caché: ejecute php artisan config:clear.',
        ];

        return $pistas[$codigo] ?? '';
    }

    /**
     * Abre el archivo subido para leerlo. Los temporales de Livewire están normalmente en el
     * disco del servidor; si estuvieran en otro disco, se leen a través de ese disco.
     *
     * @return resource|null
     */
    private static function abrirParaLeer(UploadedFile $archivo)
    {
        $ruta = $archivo->getRealPath();
        if (is_string($ruta) && $ruta !== '' && is_file($ruta) && is_readable($ruta)) {
            $flujo = @fopen($ruta, 'rb');
            if (is_resource($flujo)) {
                return $flujo;
            }
        }

        if (method_exists($archivo, 'readStream')) {
            try {
                $flujo = $archivo->readStream();
                if (is_resource($flujo)) {
                    return $flujo;
                }
            } catch (\Throwable $e) {
                // Se informa abajo como "no se pudo leer el archivo temporal".
            }
        }

        return null;
    }

    /** Adaptador de S3 del disco "s3", o null si el disco no es de S3 (p. ej. en las pruebas). */
    private static function adaptadorS3(): ?AwsS3Adapter
    {
        $disco = Storage::disk(self::DISCO_S3);
        if (!method_exists($disco, 'getDriver')) {
            return null;
        }
        $adaptador = $disco->getDriver()->getAdapter();

        return $adaptador instanceof AwsS3Adapter ? $adaptador : null;
    }

    /**
     * Los metadatos de S3 viajan como cabeceras HTTP: solo ASCII. Lo que tenga tildes
     * (p. ej. el nombre original del archivo) se guarda codificado con rawurlencode().
     */
    private static function limpiarMetadatos(array $metadatos): array
    {
        $limpios = [];
        foreach ($metadatos as $clave => $valor) {
            $clave = strtolower(preg_replace('/[^A-Za-z0-9-]/', '-', (string) $clave));
            $valor = (string) $valor;
            if (preg_match('/[^\x20-\x7E]/', $valor) || $clave === 'nombre-original') {
                $valor = rawurlencode($valor);
            }
            $limpios[$clave] = substr($valor, 0, 300);
        }

        return $limpios;
    }

    /** Nombre original guardado en los metadatos, o el de la clave si no es utilizable. */
    private static function nombreOriginal(array $metadatos, string $clave): string
    {
        $original = isset($metadatos['nombre-original']) ? rawurldecode($metadatos['nombre-original']) : '';
        if ($original === '' || strpbrk($original, "/\\\0") !== false || !mb_check_encoding($original, 'UTF-8')) {
            return self::nombreVisible(self::PREFIJO_S3 . $clave);
        }

        return $original;
    }

    private static function disposicionPara(string $tipo, string $disposicion): string
    {
        $tipo = strtolower(trim(explode(';', $tipo)[0]));

        return $disposicion === 'inline' && in_array($tipo, self::TIPOS_EN_LINEA, true) ? 'inline' : 'attachment';
    }

    private static function esRutaAbsoluta(string $ruta): bool
    {
        return (bool) preg_match('#^([A-Za-z]:[\\\\/]|/|\\\\\\\\)#', $ruta);
    }
}
