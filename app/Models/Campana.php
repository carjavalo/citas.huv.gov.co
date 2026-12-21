<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Support\Archivos;
use Illuminate\Database\Eloquent\Model;

class Campana extends Model
{
    use HasFactory;

    protected $table = 'campanas';

    protected $fillable = [
        'titulo',
        'descripcion',
        'imagen',
        'video',
        'archivo_pdf',
        'categoria',
        'estado',
        'fecha_inicio',
        'fecha_fin',
        'visible',
        'color_texto',
        'fuente_texto',
        'tamano_texto',
        'orden',
        'user_id',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
        'visible' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActivas($query)
    {
        return $query->where('estado', 'publicado')
                    ->where('visible', true)
                    ->where('fecha_inicio', '<=', now())
                    ->where('fecha_fin', '>=', now());
    }

    public function scopeProgramadas($query)
    {
        return $query->where('estado', 'programado')
                    ->where('fecha_inicio', '>', now());
    }

    // Campañas que deben verse hoy en la pantalla de inicio de sesión: publicadas, o programadas
    // cuya fecha de inicio ya llegó, visibles y dentro de su rango de fechas (sin fecha = sin límite).
    public function scopeVigentes($query)
    {
        $hoy = today()->toDateString();

        return $query->where('visible', true)
            ->where(function ($q) use ($hoy) {
                $q->where('estado', 'publicado')
                  ->orWhere(function ($q) use ($hoy) {
                      $q->where('estado', 'programado')->whereDate('fecha_inicio', '<=', $hoy);
                  });
            })
            ->where(function ($q) use ($hoy) {
                $q->whereNull('fecha_inicio')->orWhereDate('fecha_inicio', '<=', $hoy);
            })
            ->where(function ($q) use ($hoy) {
                $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $hoy);
            });
    }

    public function getImagenUrlAttribute()
    {
        return self::urlDe($this->imagen, $this->id, 'imagen');
    }

    public function getVideoUrlAttribute()
    {
        return self::urlDe($this->video, $this->id, 'video');
    }

    public function getPdfUrlAttribute()
    {
        return self::urlDe($this->archivo_pdf, $this->id, 'pdf');
    }

    /**
     * Dirección para mostrar un archivo de la campaña.
     * - En S3 (campañas nuevas): la ruta campanas.archivo, que redirige a un enlace temporal de S3.
     * - En el disco (campañas anteriores): /storage/..., como siempre.
     *
     * @param string $tipo imagen | video | pdf
     */
    public static function urlDe(?string $ruta, $campanaId, string $tipo): ?string
    {
        if (!$ruta) {
            return null;
        }

        return Archivos::esS3($ruta)
            ? route('campanas.archivo', ['campana' => $campanaId, 'tipo' => $tipo])
            : asset('storage/' . $ruta);
    }
}
