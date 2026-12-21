<?php

namespace App\Console\Commands;

use App\Support\Archivos;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Libera espacio en el disco del servidor (public/Documentos) borrando los documentos de
 * solicitudes de cita ANTIGUAS (creadas hasta --hasta, por defecto 2025-12-31):
 *
 *   1. Solicitudes RECHAZADAS: los archivos que tienen registrados.
 *   2. Solicitudes ELIMINADAS (ya no están en la base de datos): las carpetas
 *      Documentos/usuario{id}/solicitud_{n} que ninguna solicitud usa.
 *
 * Reglas para no dañar las solicitudes que se conservan:
 *   - Sin --ejecutar solo SIMULA: dice qué borraría y cuánto espacio libera.
 *   - Nunca se borra un archivo que use otra solicitud (de cualquier estado o fecha). Antes de
 *     2026 la carpeta de una solicitud se numeraba contando carpetas, y una solicitud nueva podía
 *     caer en la carpeta (y hasta en el mismo archivo) de una vieja.
 *   - Nunca se borra un archivo modificado después de --hasta.
 *   - De las solicitudes eliminadas solo se borran carpetas en las que NINGÚN archivo está
 *     registrado en una solicitud, ni aparece en un correo en cola.
 *   - Solo dentro de public/Documentos; nunca archivos de S3 (rutas "s3:").
 *   - La base de datos no se modifica. Cada ejecución deja un informe CSV en
 *     storage/app/limpieza-documentos/.
 *
 *   php artisan solicitudes:limpiar-documentos-antiguos              (simulación)
 *   php artisan solicitudes:limpiar-documentos-antiguos --ejecutar   (borra, pide confirmación)
 */
class LimpiarDocumentosAntiguos extends Command
{
    protected $signature = 'solicitudes:limpiar-documentos-antiguos
        {--hasta=2025-12-31 : Último día incluido (AAAA-MM-DD): solicitudes creadas y archivos modificados hasta ese día}
        {--estados=Rechazada,Rechazado : Estados cuyas solicitudes antiguas pierden sus documentos (separados por coma)}
        {--sin-eliminadas : No borrar las carpetas de solicitudes eliminadas}
        {--ejecutar : Borrar de verdad (sin esto solo se simula)}
        {--forzar : Con --ejecutar, no pedir confirmación}';

    protected $description = 'Borra del disco los documentos de solicitudes rechazadas o eliminadas hasta 2025-12-31 (simula si no se pasa --ejecutar)';

    /** Columnas de la tabla solicitudes que guardan rutas de documentos. */
    private const CAMPOS = ['pachis', 'pacordmed', 'pacdocid', 'pacauto', 'soporte_patologia', 'certfdo_cita'];

    /** @var string Ruta real de public/Documentos */
    private $raiz;

    public function handle()
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->option('hasta'))) {
            $this->error('--hasta debe tener el formato AAAA-MM-DD.');

            return self::FAILURE;
        }
        $hasta = Carbon::createFromFormat('Y-m-d', $this->option('hasta'))->endOfDay();
        if ($hasta->greaterThanOrEqualTo(now()->startOfDay())) {
            $this->error('--hasta debe ser una fecha pasada.');

            return self::FAILURE;
        }
        $limite = $hasta->getTimestamp();
        $estados = array_values(array_filter(array_map(function ($e) {
            return mb_strtolower(trim($e));
        }, explode(',', (string) $this->option('estados')))));

        $raiz = realpath(Storage::disk('upload')->path('Documentos'));
        if ($raiz === false || !is_dir($raiz)) {
            $this->info('No existe la carpeta Documentos: no hay nada que limpiar.');

            return self::SUCCESS;
        }
        $this->raiz = $raiz;

        $this->line('Carpeta: ' . $raiz);
        $this->line('Hasta  : ' . $hasta->toDateTimeString() . '   Estados: ' . implode(', ', $estados));
        $this->line('Modo   : ' . ($this->option('ejecutar') ? 'BORRAR' : 'simulación (no se borra nada)'));
        $this->line('');

        // 1. Qué usa cada solicitud. Las que NO son objetivo protegen sus archivos.
        $protegidos = [];          // clave de archivo => true (lo usa una solicitud que se conserva)
        $referenciados = [];       // clave de archivo => true (lo usa cualquier solicitud)
        $carpetasEnUso = [];       // clave de carpeta => true (alguna solicitud tiene un archivo allí)
        $objetivo = [];            // documentos de las solicitudes rechazadas antiguas

        DB::table('solicitudes')
            ->select(array_merge(['id', 'estado', 'created_at'], self::CAMPOS))
            ->orderBy('id')
            ->chunk(2000, function ($filas) use ($estados, $hasta, &$protegidos, &$referenciados, &$carpetasEnUso, &$objetivo) {
                foreach ($filas as $fila) {
                    $creada = $fila->created_at ? Carbon::parse($fila->created_at) : null;
                    $esObjetivo = $creada !== null
                        && $creada->lessThanOrEqualTo($hasta)
                        && in_array(mb_strtolower(trim((string) $fila->estado)), $estados, true);

                    foreach (self::CAMPOS as $campo) {
                        $ruta = $fila->{$campo};
                        if (!$this->esRutaDelDisco($ruta)) {
                            continue;
                        }
                        foreach ($this->claves($ruta) as $clave) {
                            $referenciados[$clave] = true;
                            $carpetasEnUso[$this->carpetaDe($clave)] = true;
                            if (!$esObjetivo) {
                                $protegidos[$clave] = true;
                            }
                        }
                        if ($esObjetivo) {
                            $objetivo[] = [
                                'ruta'      => $ruta,
                                'solicitud' => $fila->id,
                                'estado'    => $fila->estado,
                                'creada'    => (string) $fila->created_at,
                            ];
                        }
                    }
                }
            });

        // 2. Carpetas de los correos que siguen en cola (o fallidos): no se tocan.
        $carpetasEnCorreos = $this->carpetasEnCorreos();

        $candidatos = [];   // ruta real => datos
        $omitidos = [];     // motivo => cantidad
        $informe = [];

        // 3. Documentos de solicitudes rechazadas antiguas.
        foreach ($objetivo as $doc) {
            $real = $this->resolver($doc['ruta']);
            $motivo = null;
            if ($real === null) {
                $motivo = 'ya no está en el disco';
            } else {
                $clave = $this->claveDeArchivo($real);
                if (isset($protegidos[$clave])) {
                    $motivo = 'lo usa otra solicitud que se conserva';
                } elseif (isset($carpetasEnCorreos[$this->carpetaDe($clave)])) {
                    $motivo = 'su carpeta está en un correo en cola';
                } elseif (filemtime($real) > $limite) {
                    $motivo = 'modificado después de ' . $hasta->toDateString();
                }
            }

            if ($motivo !== null) {
                $omitidos[$motivo] = ($omitidos[$motivo] ?? 0) + 1;
                $informe[] = ['omitido', $motivo, 'rechazada', $doc['solicitud'], $doc['estado'], $doc['creada'], $doc['ruta'], '', ''];
                continue;
            }
            if (!isset($candidatos[$real])) {
                $candidatos[$real] = ['tipo' => 'rechazada', 'solicitud' => $doc['solicitud'], 'estado' => $doc['estado'], 'creada' => $doc['creada']];
            }
        }

        // 4. Carpetas de solicitudes eliminadas: ninguna solicitud tiene archivos en ellas.
        if (!$this->option('sin-eliminadas')) {
            foreach ($this->carpetasDeSolicitudes() as $carpeta) {
                $claveCarpeta = $this->claveDeArchivo($carpeta);
                if (isset($carpetasEnUso[$claveCarpeta])) {
                    continue; // alguna solicitud (que exista) usa esta carpeta
                }
                foreach ($this->archivosDe($carpeta) as $real) {
                    $clave = $this->claveDeArchivo($real);
                    $motivo = null;
                    if (isset($referenciados[$clave])) {
                        $motivo = 'lo usa otra solicitud que se conserva';
                    } elseif (isset($carpetasEnCorreos[$claveCarpeta])) {
                        $motivo = 'su carpeta está en un correo en cola';
                    } elseif (filemtime($real) > $limite) {
                        $motivo = 'modificado después de ' . $hasta->toDateString();
                    }
                    if ($motivo !== null) {
                        $omitidos[$motivo] = ($omitidos[$motivo] ?? 0) + 1;
                        $informe[] = ['omitido', $motivo, 'eliminada', '', '', '', $this->relativa($real), '', date('Y-m-d H:i:s', filemtime($real))];
                        continue;
                    }
                    if (!isset($candidatos[$real])) {
                        $candidatos[$real] = ['tipo' => 'eliminada', 'solicitud' => '', 'estado' => '', 'creada' => ''];
                    }
                }
            }
        }

        // 5. Resumen
        $porTipo = ['rechazada' => [0, 0], 'eliminada' => [0, 0]];
        foreach ($candidatos as $real => $datos) {
            $tamano = (int) @filesize($real);
            $porTipo[$datos['tipo']][0]++;
            $porTipo[$datos['tipo']][1] += $tamano;
            $candidatos[$real]['tamano'] = $tamano;
            $candidatos[$real]['modificado'] = date('Y-m-d H:i:s', (int) @filemtime($real));
        }
        $total = $porTipo['rechazada'][1] + $porTipo['eliminada'][1];

        $this->table(['Documentos a borrar', 'Archivos', 'Espacio'], [
            ['De solicitudes rechazadas', $porTipo['rechazada'][0], $this->mb($porTipo['rechazada'][1])],
            ['De solicitudes eliminadas', $porTipo['eliminada'][0], $this->mb($porTipo['eliminada'][1])],
            ['Total', count($candidatos), $this->mb($total)],
        ]);
        if ($omitidos) {
            $this->line('No se borran (se conservan):');
            foreach ($omitidos as $motivo => $cantidad) {
                $this->line('  ' . str_pad((string) $cantidad, 7, ' ', STR_PAD_LEFT) . '  ' . $motivo);
            }
        }

        $ejecutar = (bool) $this->option('ejecutar');
        if ($ejecutar && $candidatos && !$this->option('forzar')
            && !$this->confirm('¿Borrar ' . count($candidatos) . ' archivos (' . $this->mb($total) . ')? No se puede deshacer.')) {
            $ejecutar = false;
            $this->warn('Cancelado: no se borró nada.');
        }

        // 6. Borrar (o solo listar) y dejar el informe.
        $borrados = 0;
        $liberado = 0;
        $fallidos = 0;
        $carpetas = [];
        foreach ($candidatos as $real => $datos) {
            $accion = 'se borraría';
            if ($ejecutar) {
                if ($this->dentroDeLaRaiz($real) && is_file($real) && !is_link($real) && @unlink($real)) {
                    $accion = 'borrado';
                    $borrados++;
                    $liberado += $datos['tamano'];
                    $carpetas[dirname($real)] = true;
                } else {
                    $accion = 'no se pudo borrar';
                    $fallidos++;
                }
            }
            $informe[] = [$accion, '', $datos['tipo'], $datos['solicitud'], $datos['estado'], $datos['creada'], $this->relativa($real), $datos['tamano'], $datos['modificado']];
        }
        $this->borrarCarpetasVacias(array_keys($carpetas));

        $archivoInforme = $this->escribirInforme($informe, $ejecutar);
        $this->line('');
        $this->line('Informe: ' . $archivoInforme);

        if (!$ejecutar) {
            if (!$this->option('ejecutar')) {
                $this->info('Simulación: no se borró nada. Para borrar, agregue --ejecutar.');
            }

            return self::SUCCESS;
        }

        $this->info('Borrados ' . $borrados . ' archivos; espacio liberado: ' . $this->mb($liberado) . '.');
        if ($fallidos) {
            $this->error($fallidos . ' archivos no se pudieron borrar (ver el informe).');
        }
        Log::info('Limpieza de documentos antiguos', [
            'hasta' => $hasta->toDateString(), 'estados' => $estados, 'borrados' => $borrados,
            'liberado_bytes' => $liberado, 'fallidos' => $fallidos, 'informe' => $archivoInforme,
        ]);

        return $fallidos ? self::FAILURE : self::SUCCESS;
    }

    /** Ruta guardada que apunta al disco del servidor (no S3, no vacía ni "pendiente"). */
    private function esRutaDelDisco($ruta): bool
    {
        return is_string($ruta) && trim($ruta) !== '' && !Archivos::esS3($ruta)
            && !in_array(strtolower(trim($ruta)), ['pendiente', 'null'], true);
    }

    /**
     * Claves con que se compara una ruta guardada con los archivos del disco: barras normales,
     * desde "documentos/", Unicode NFC y en minúsculas; también la versión sin codificación URL
     * (así la ve /documento/ver). Comparar de más solo puede proteger archivos de más.
     */
    private function claves(string $ruta): array
    {
        return array_values(array_unique([
            $this->clave($ruta),
            $this->clave(urldecode($ruta)),
            $this->clave(rawurldecode($ruta)),
        ]));
    }

    private function clave(string $ruta): string
    {
        $ruta = preg_replace('#/+#', '/', str_replace('\\', '/', trim($ruta)));
        $posicion = stripos($ruta, 'Documentos/');
        $ruta = $posicion !== false ? substr($ruta, $posicion) : ltrim($ruta, '/');

        return mb_strtolower($this->nfc($ruta), 'UTF-8');
    }

    /** Clave de un archivo o carpeta real del disco. */
    private function claveDeArchivo(string $real): string
    {
        return $this->clave($this->relativa($real));
    }

    private function carpetaDe(string $clave): string
    {
        $posicion = strrpos($clave, '/');

        return $posicion === false ? '' : substr($clave, 0, $posicion);
    }

    /** "Documentos/usuario5/solicitud_2/x.pdf" a partir de la ruta real. */
    private function relativa(string $real): string
    {
        return 'Documentos/' . ltrim(str_replace('\\', '/', substr($real, strlen($this->raiz))), '/');
    }

    private function nfc(string $texto): string
    {
        if (class_exists(\Normalizer::class)) {
            $normalizado = \Normalizer::normalize($texto, \Normalizer::FORM_C);
            if (is_string($normalizado)) {
                return $normalizado;
            }
        }

        return $texto;
    }

    private function dentroDeLaRaiz(string $real): bool
    {
        return strpos($real, $this->raiz . DIRECTORY_SEPARATOR) === 0;
    }

    /**
     * Archivo real al que apunta una ruta guardada, como lo encuentra /documento/ver: la ruta
     * exacta, sin codificación URL, o un nombre igual sin distinguir mayúsculas ni forma Unicode.
     */
    private function resolver(string $ruta): ?string
    {
        $relativa = ltrim(preg_replace('#/+#', '/', str_replace('\\', '/', trim($ruta))), '/');
        $posicion = stripos($relativa, 'Documentos/');
        if ($posicion === false) {
            return null;
        }
        $relativa = substr($relativa, $posicion + strlen('Documentos/'));
        if ($relativa === '' || preg_match('#(^|/)\.\.(/|$)#', $relativa)) {
            return null;
        }

        foreach (array_unique([$relativa, urldecode($relativa), rawurldecode($relativa)]) as $intento) {
            $completa = $this->raiz . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $intento);
            if (is_file($completa) && !is_link($completa)) {
                $real = realpath($completa);

                return $real !== false && $this->dentroDeLaRaiz($real) ? $real : null;
            }
        }

        $directorio = $this->raiz . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, dirname($relativa));
        if (!is_dir($directorio)) {
            return null;
        }
        $buscado = mb_strtolower($this->nfc(basename(urldecode($relativa))), 'UTF-8');
        foreach (scandir($directorio) ?: [] as $nombre) {
            $completa = $directorio . DIRECTORY_SEPARATOR . $nombre;
            if ($nombre !== '.' && $nombre !== '..' && is_file($completa) && !is_link($completa)
                && mb_strtolower($this->nfc($nombre), 'UTF-8') === $buscado) {
                $real = realpath($completa);

                return $real !== false && $this->dentroDeLaRaiz($real) ? $real : null;
            }
        }

        return null;
    }

    /** Carpetas Documentos/usuario{id}/solicitud_{n} que existen en el disco. */
    private function carpetasDeSolicitudes(): \Generator
    {
        foreach (scandir($this->raiz) ?: [] as $usuario) {
            $rutaUsuario = $this->raiz . DIRECTORY_SEPARATOR . $usuario;
            if (!preg_match('/^usuario\d+$/i', $usuario) || !is_dir($rutaUsuario) || is_link($rutaUsuario)) {
                continue;
            }
            foreach (scandir($rutaUsuario) ?: [] as $solicitud) {
                $rutaSolicitud = $rutaUsuario . DIRECTORY_SEPARATOR . $solicitud;
                if (preg_match('/^solicitud_/i', $solicitud) && is_dir($rutaSolicitud) && !is_link($rutaSolicitud)) {
                    yield $rutaSolicitud;
                }
            }
        }
    }

    /** Archivos (no enlaces ni subcarpetas) de una carpeta. */
    private function archivosDe(string $carpeta): array
    {
        $archivos = [];
        foreach (scandir($carpeta) ?: [] as $nombre) {
            $completa = $carpeta . DIRECTORY_SEPARATOR . $nombre;
            if ($nombre !== '.' && $nombre !== '..' && is_file($completa) && !is_link($completa)) {
                $archivos[] = $completa;
            }
        }

        return $archivos;
    }

    /** Claves de las carpetas Documentos/usuario{id}/solicitud_{n} que aparecen en correos en cola o fallidos. */
    private function carpetasEnCorreos(): array
    {
        $carpetas = [];
        foreach (['jobs', 'failed_jobs'] as $tabla) {
            if (!Schema::hasTable($tabla)) {
                continue;
            }
            DB::table($tabla)->select('payload')->orderBy('id')->chunk(500, function ($filas) use (&$carpetas) {
                foreach ($filas as $fila) {
                    $texto = str_replace(['\\\\', '\\/'], '/', (string) $fila->payload);
                    if (preg_match_all('#Documentos[/\\\\]+(usuario\d+)[/\\\\]+(solicitud_[^/\\\\"\s;]+)#i', $texto, $m, PREG_SET_ORDER)) {
                        foreach ($m as $coincidencia) {
                            $carpetas[$this->clave('Documentos/' . $coincidencia[1] . '/' . $coincidencia[2])] = true;
                        }
                    }
                }
            });
        }

        return $carpetas;
    }

    /** Borra las carpetas de solicitud (y de usuario) que quedaron vacías. */
    private function borrarCarpetasVacias(array $carpetas): void
    {
        $usuarios = [];
        foreach ($carpetas as $carpeta) {
            if ($this->dentroDeLaRaiz($carpeta) && is_dir($carpeta) && count(scandir($carpeta) ?: []) <= 2) {
                @rmdir($carpeta);
            }
            $usuarios[dirname($carpeta)] = true;
        }
        foreach (array_keys($usuarios) as $usuario) {
            if ($this->dentroDeLaRaiz($usuario) && is_dir($usuario) && count(scandir($usuario) ?: []) <= 2) {
                @rmdir($usuario);
            }
        }
    }

    private function escribirInforme(array $filas, bool $borro): string
    {
        $carpeta = storage_path('app/limpieza-documentos');
        if (!is_dir($carpeta)) {
            mkdir($carpeta, 0775, true);
        }
        $archivo = $carpeta . DIRECTORY_SEPARATOR . 'limpieza-' . now()->format('Ymd-His')
            . ($borro ? '-borrado' : '-simulacion') . '.csv';
        $salida = fopen($archivo, 'w');
        fwrite($salida, "\xEF\xBB\xBF"); // BOM: Excel lo abre con tildes
        fputcsv($salida, ['accion', 'motivo', 'tipo', 'solicitud_id', 'estado', 'creada', 'ruta', 'bytes', 'modificado'], ';');
        foreach ($filas as $fila) {
            fputcsv($salida, $fila, ';');
        }
        fclose($salida);

        return $archivo;
    }

    private function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }
}
