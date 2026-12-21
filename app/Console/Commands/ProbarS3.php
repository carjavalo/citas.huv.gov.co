<?php

namespace App\Console\Commands;

use App\Support\Archivos;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Prueba la conexión con Amazon S3 tal como la usa el aplicativo: revisa el entorno, sube un
 * archivo de prueba a AWS_ROOT/pruebas/, lo lee, genera un enlace temporal y lo borra.
 * Si algo falla, muestra el código de AWS y qué revisar.
 *
 *   php artisan archivos:probar-s3
 */
class ProbarS3 extends Command
{
    protected $signature = 'archivos:probar-s3';

    protected $description = 'Verifica que el aplicativo pueda guardar, leer y borrar archivos en Amazon S3';

    public function handle()
    {
        $config = config('filesystems.disks.s3');

        $this->line('Configuración (sin las llaves):');
        $this->line('  ARCHIVOS_DISCO      : ' . config('archivos.disco_nuevos') . (Archivos::usaS3() ? '' : '  <-- los archivos nuevos NO van a S3'));
        $this->line('  ARCHIVOS_RESPALDO_LOCAL: ' . (Archivos::respaldoLocalActivo()
            ? 'sí (si S3 falla, los archivos se guardan en el disco del servidor)'
            : 'no (si S3 falla, el usuario ve el error)'));
        $this->line('  AWS_BUCKET          : ' . ($config['bucket'] ?: '(vacío)'));
        $this->line('  AWS_DEFAULT_REGION  : ' . ($config['region'] ?: '(vacío)'));
        $this->line('  AWS_ROOT (carpeta)  : ' . ($config['root'] ?: '(raíz del bucket)'));
        $this->line('  AWS_ACCESS_KEY_ID   : ' . (empty($config['key']) ? '(vacío)' : 'definida'));
        $this->line('  AWS_SECRET_ACCESS_KEY: ' . (empty($config['secret']) ? '(vacío)' : 'definida'));
        $this->line('');

        if (!$this->revisarEntorno()) {
            return self::FAILURE;
        }

        if (empty($config['bucket']) || empty($config['region']) || empty($config['key']) || empty($config['secret'])) {
            $this->error('Faltan datos de S3 en el .env. Luego de completarlos ejecute: php artisan config:clear');

            return self::FAILURE;
        }

        $temporal = tempnam(sys_get_temp_dir(), 'pruebas3');
        file_put_contents($temporal, 'Prueba de S3 del aplicativo de citas - ' . now()->toDateTimeString());
        $archivo = new UploadedFile($temporal, 'prueba-conexion-ñ.txt', 'text/plain', null, true);
        $ruta = null;
        $anterior = config('archivos.disco_nuevos');
        $respaldoAnterior = config('archivos.respaldo_local');
        $paso = '1. Subida';

        try {
            // La prueba siempre va a S3 y sin el respaldo en disco: si S3 falla, debe decirlo.
            config(['archivos.disco_nuevos' => 's3', 'archivos.respaldo_local' => false]);
            $ruta = Archivos::guardar($archivo, 'pruebas', 'prueba-' . now()->format('Ymd-His') . '.txt', [
                'tipo-documento' => 'PRUEBA',
            ]);
            $this->info('1. Subida ...................... OK  (' . $ruta . ')');

            $paso = '2. Lectura';
            $leido = Storage::disk('s3')->get(Archivos::claveS3($ruta));
            if ($leido !== file_get_contents($temporal)) {
                throw new \RuntimeException('El contenido leído no coincide con el subido.');
            }
            $this->info('2. Lectura ...................... OK');

            $paso = '3. Enlace temporal';
            $url = Archivos::urlTemporal($ruta, 5);
            $this->info('3. Enlace temporal (campañas) ... OK  (' . strtok($url, '?') . '?...)');

            $paso = '4. Borrado';
            Archivos::eliminar($ruta);
            if (Archivos::existe($ruta)) {
                throw new \RuntimeException('El archivo de prueba no se pudo borrar (falta s3:DeleteObject).');
            }
            $ruta = null;
            $this->info('4. Borrado ...................... OK');
            $this->line('');
            $this->info('S3 quedó listo: los archivos nuevos se guardarán en el bucket "' . $config['bucket']
                . '", carpeta "' . ($config['root'] ?: '/') . '".');
            $this->line('Si el sitio web sigue fallando, reinicie Apache/PHP para que tome el código y el .env nuevos.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $error = Archivos::describirError($e);
            $this->error($paso . ': FALLÓ');
            $this->line('  Código : ' . $error['codigo'] . (isset($error['http']) ? ' (HTTP ' . $error['http'] . ')' : ''));
            $this->line('  Detalle: ' . ($error['mensaje'] ?? $e->getMessage()));
            if (!empty($error['region_bucket']) && $error['region_bucket'] !== $config['region']) {
                $this->line('  El bucket está en la región "' . $error['region_bucket'] . '": ponga AWS_DEFAULT_REGION=' . $error['region_bucket']);
            }
            $pista = Archivos::pistaPara($error['codigo']);
            $this->line('  Qué revisar: ' . ($pista ?: 'llaves, región, nombre del bucket y permisos s3:PutObject, s3:GetObject, s3:DeleteObject y s3:ListBucket sobre la carpeta.'));

            return self::FAILURE;
        } finally {
            config(['archivos.disco_nuevos' => $anterior, 'archivos.respaldo_local' => $respaldoAnterior]);
            if ($ruta) {
                Archivos::eliminar($ruta);
            }
            @unlink($temporal);
        }
    }

    /** Revisa lo que suele fallar en un servidor antes de hablar con Amazon. */
    private function revisarEntorno(): bool
    {
        $bien = true;
        $this->line('Entorno:');
        $this->line('  PHP ' . PHP_VERSION . ', php.ini: ' . (php_ini_loaded_file() ?: '(ninguno)'));

        if (app()->configurationIsCached()) {
            $this->warn('  La configuración está en caché: los cambios del .env no se aplican hasta ejecutar php artisan config:clear (o config:cache de nuevo).');
        }

        foreach (['curl', 'openssl', 'simplexml', 'mbstring', 'json'] as $extension) {
            if (!extension_loaded($extension)) {
                $this->error('  Falta la extensión de PHP "' . $extension . '" (actívela en el php.ini).');
                $bien = false;
            }
        }

        if (PHP_VERSION_ID < 80100) {
            $this->error('  PHP ' . PHP_VERSION . ': el paquete aws/aws-sdk-php de composer.lock necesita PHP 8.1 o superior.');
            $bien = false;
        }

        if (!class_exists(\Aws\S3\S3Client::class) || !class_exists(\League\Flysystem\AwsS3v3\AwsS3Adapter::class)) {
            $this->error('  Falta el paquete de S3 (league/flysystem-aws-s3-v3 y aws/aws-sdk-php). En la carpeta del proyecto ejecute:');
            $this->error('    composer install --no-dev --optimize-autoloader');
            $bien = false;
        }

        if (config('filesystems.default') === 's3') {
            $this->warn('  FILESYSTEM_DRIVER=s3: déjelo en local (el aplicativo sube a S3 por su cuenta).');
        }

        $discoTemporal = config('livewire.temporary_file_upload.disk') ?: config('filesystems.default');
        $carpetaTemporal = storage_path('app/' . (config('livewire.temporary_file_upload.directory') ?: 'livewire-tmp'));
        $this->line('  Temporales de Livewire: disco "' . $discoTemporal . '"' . ($discoTemporal === 'local' ? ' (' . $carpetaTemporal . ')' : ''));
        if ($discoTemporal === 'local' && !is_writable(is_dir($carpetaTemporal) ? $carpetaTemporal : storage_path('app'))) {
            $this->error('  El servidor web no podrá escribir en ' . $carpetaTemporal . ': revise permisos.');
            $bien = false;
        }

        $certificados = config('filesystems.disks.s3.http.verify');
        if (is_string($certificados)) {
            $this->line('  Certificados (AWS_CA_BUNDLE): ' . $certificados . (is_readable($certificados) ? '' : '  <-- NO existe o no se puede leer'));
        } elseif (!ini_get('curl.cainfo') && !ini_get('openssl.cafile') && PHP_OS_FAMILY === 'Windows') {
            $this->warn('  El php.ini no define curl.cainfo ni openssl.cafile: en Windows eso suele dar "cURL error 60".');
        }

        $this->line('  Ojo: este comando usa el PHP de la consola; el sitio web puede usar otro php.ini.');
        $this->line('');

        return $bien;
    }
}
