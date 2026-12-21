<?php

namespace App\Console\Commands;

use App\Support\Archivos;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Prueba la conexión con Amazon S3 tal como la usa el aplicativo: sube un archivo de
 * prueba a AWS_ROOT/pruebas/, lo lee, genera un enlace temporal y lo borra.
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
        $this->line('  AWS_BUCKET          : ' . ($config['bucket'] ?: '(vacío)'));
        $this->line('  AWS_DEFAULT_REGION  : ' . ($config['region'] ?: '(vacío)'));
        $this->line('  AWS_ROOT (carpeta)  : ' . ($config['root'] ?: '(raíz del bucket)'));
        $this->line('  AWS_ACCESS_KEY_ID   : ' . (empty($config['key']) ? '(vacío)' : 'definida'));
        $this->line('  AWS_SECRET_ACCESS_KEY: ' . (empty($config['secret']) ? '(vacío)' : 'definida'));
        $this->line('');

        if (empty($config['bucket']) || empty($config['region']) || empty($config['key']) || empty($config['secret'])) {
            $this->error('Faltan datos de S3 en el .env. Luego de completarlos ejecute: php artisan config:clear');

            return self::FAILURE;
        }

        $temporal = tempnam(sys_get_temp_dir(), 'pruebas3');
        file_put_contents($temporal, 'Prueba de S3 del aplicativo de citas - ' . now()->toDateTimeString());
        $archivo = new UploadedFile($temporal, 'prueba-conexion-ñ.txt', 'text/plain', null, true);
        $ruta = null;

        try {
            $anterior = config('archivos.disco_nuevos');
            config(['archivos.disco_nuevos' => 's3']); // la prueba siempre va a S3

            $ruta = Archivos::guardar($archivo, 'pruebas', 'prueba-' . now()->format('Ymd-His') . '.txt', [
                'tipo-documento' => 'PRUEBA',
            ]);
            config(['archivos.disco_nuevos' => $anterior]);
            $this->info('1. Subida ...................... OK  (' . $ruta . ')');

            $leido = Storage::disk('s3')->get(Archivos::claveS3($ruta));
            if ($leido !== file_get_contents($temporal)) {
                throw new \RuntimeException('El contenido leído no coincide con el subido.');
            }
            $this->info('2. Lectura ...................... OK');

            $url = Archivos::urlTemporal($ruta, 5);
            $this->info('3. Enlace temporal (campañas) ... OK  (' . strtok($url, '?') . '?...)');

            Archivos::eliminar($ruta);
            if (Archivos::existe($ruta)) {
                throw new \RuntimeException('El archivo de prueba no se pudo borrar.');
            }
            $ruta = null;
            $this->info('4. Borrado ...................... OK');
            $this->line('');
            $this->info('S3 quedó listo: los archivos nuevos se guardarán en el bucket "' . $config['bucket']
                . '", carpeta "' . ($config['root'] ?: '/') . '".');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $causa = $e->getPrevious() ? $e->getPrevious()->getMessage() : $e->getMessage();
            $this->error('Falló: ' . $e->getMessage());
            if ($causa !== $e->getMessage()) {
                $this->error('Detalle: ' . $causa);
            }
            $this->line('Revise llaves, región, nombre del bucket y que el usuario de AWS tenga permiso de');
            $this->line('s3:PutObject, s3:GetObject, s3:DeleteObject y s3:ListBucket sobre esa carpeta.');

            return self::FAILURE;
        } finally {
            if ($ruta) {
                Archivos::eliminar($ruta);
            }
            @unlink($temporal);
        }
    }
}
