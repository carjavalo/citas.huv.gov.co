<?php

namespace App\Http\Controllers;

use App\Models\Campana;
use App\Support\Archivos;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ArchivoPublicoController extends Controller
{
    /**
     * Sirve los archivos del disco "public" (storage/app/public) en /storage/*,
     * por ejemplo las imágenes, videos y PDF de Campañas.
     *
     * Solo se ejecuta cuando el servidor no tiene el enlace public/storage
     * (php artisan storage:link): si el enlace existe, el servidor web entrega
     * el archivo directamente y la petición nunca llega a Laravel.
     *
     * BinaryFileResponse envía el tipo MIME correcto y atiende peticiones Range,
     * que el navegador usa para reproducir y adelantar los <video>.
     *
     * @param string $path - Ruta relativa dentro de storage/app/public
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function mostrar($path)
    {
        $path = str_replace('\\', '/', $path);

        if ($path === '' || Str::contains($path, ['..', "\0"])) {
            abort(404);
        }

        $raiz = realpath(Storage::disk('public')->path(''));
        $archivo = realpath(Storage::disk('public')->path($path));

        // El archivo debe existir y quedar dentro de storage/app/public
        if ($raiz === false || $archivo === false || !is_file($archivo)
            || !Str::startsWith($archivo, rtrim($raiz, '\\/') . DIRECTORY_SEPARATOR)) {
            abort(404);
        }

        return response()->file($archivo, [
            'Cache-Control' => 'public, max-age=2592000',
        ]);
    }

    /**
     * Imagen, video o PDF de una campaña. Las campañas nuevas tienen sus archivos en S3
     * (bucket privado): se redirige a un enlace temporal firmado, que el navegador usa
     * directamente (también para adelantar los videos). Las anteriores siguen en /storage.
     *
     * Es pública porque las campañas se muestran en la página de ingreso.
     *
     * @param int    $campana Id de la campaña
     * @param string $tipo    imagen | video | pdf
     */
    public function campana($campana, $tipo)
    {
        $campos = ['imagen' => 'imagen', 'video' => 'video', 'pdf' => 'archivo_pdf'];
        if (!isset($campos[$tipo]) || !ctype_digit((string) $campana)) {
            abort(404);
        }

        $ruta = Campana::whereKey((int) $campana)->value($campos[$tipo]);
        if (!$ruta) {
            abort(404);
        }
        if (!Archivos::esS3($ruta)) {
            return redirect(asset('storage/' . $ruta));
        }

        try {
            $url = Archivos::urlTemporal($ruta);
        } catch (\RuntimeException $e) {
            // El disco no genera enlaces temporales (p. ej. en las pruebas): se transmite el archivo.
            return Archivos::respuesta($ruta, 'inline');
        }

        // El navegador puede reutilizar la redirección unos minutos (menos de lo que dura el enlace).
        $segundos = min(300, max(30, (int) config('archivos.minutos_url_temporal', 60) * 30));

        return redirect()->away($url)->header('Cache-Control', 'private, max-age=' . $segundos);
    }
}
