<?php

namespace App\Http\Livewire\Citas;

use App\Models\eps;
use App\Models\Pservicio;
use App\Models\servicios;
use App\Models\solicitudes;
use App\Models\Sede;
use App\Support\Archivos;
use App\Support\ErrorAlmacenamiento;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithFileUploads;

class Solicitar extends Component
{
    public $codigo = false, $selectpespec = null, $selectespec = null, $servicios = null;
    public $selectsede = null, $pservicios = null;
    public $nombres, $apellido1, $apellido2, $pacid, $correo, $eps;
    public $espec,$pespec, $estado, $historia, $autorizacion, $ordenMedica, $pacdocid, $observacion, $num_soli, $codigo_autorizacion, $soporte_patologia;
    public $procesando = false; // Bandera para evitar doble envío

    use WithFileUploads;

    protected $messages = [
        'espec.required'                    => 'Seleccione una opción.',
        'autorizacion.required'             => 'Adjunte los archivos requeridos.',
        'ordenMedica.required'              => 'Adjunte los archivos requeridos.',
        'historia.required'                 => 'Adjunte los archivos requeridos.',
        'pacdocid.required'                 => 'Adjunte los archivos requeridos.',
        'autorizacion.mimes'                => 'Solo se admiten archivos .jpg .png .pdf', 
        'ordenMedica.mimes'                 => 'Solo se admiten archivos .jpg .png .pdf', 
        'historia.mimes'                    => 'Solo se admiten archivos .jpg .png .pdf', 
        'pacdocid.mimes'                    => 'Solo se admiten archivos .jpg .png .pdf', 
        'observacion.max'                   => 'Máximo 255 carácteres.',
        'ordenMedica.max'                   => 'El archivo no puede exceder 2 Megabytes.',
        'historia.max'                      => 'El archivo no puede exceder 2 Megabytes.',
        'pacdocid.max'                      => 'El archivo no puede exceder 2 Megabytes.',
        'soporte_patologia.required'        => 'Adjunte un soporte patológico.',
    ];

    public function mount()
    {
        $this->nombres      = Auth::user()->name;
        $this->apellido1    = Auth::user()->apellido1;
        $this->apellido2    = Auth::user()->apellido2;
        $this->pacid        = Auth::user()->id;
        $this->correo       = Auth::user()->email;
        $this->eps          = eps::where('id','=',Auth::user()->eps)->pluck('nombre');
        $this->servicios    = null;
    }

    public function render()
    {
        return view('livewire.citas.solicitar',[
            'sedes' => Sede::where('estado', true)->get(),
        ]);
    }

    public function updatedselectsede()
    {
        $this->pservicios = null;
        $this->selectpespec = null;
        $this->servicios = null;
        $this->espec = null;
        
        if ($this->selectsede) {
            $this->pservicios = Pservicio::where('sede_id', $this->selectsede)
                ->where('activo', true)
                ->get();
        }
    }

    /**
     * Etiqueta del select de especialidades: cuando el servicio elegido es
     * "RADICACIÓN DE CIRUGÍA" se muestra "Proceso". Se compara por nombre
     * (sin tildes ni mayúsculas) porque el id puede variar entre servidores.
     */
    public function getEsRadicacionCirugiaProperty(): bool
    {
        if (!$this->selectpespec || !$this->pservicios) {
            return false;
        }

        $servicio = collect($this->pservicios)->firstWhere('id', $this->selectpespec);
        if (!$servicio) {
            return false;
        }

        $descripcion = Str::upper(Str::ascii(trim((string) $servicio->descripcion)));

        return Str::contains($descripcion, 'RADICACION DE CIRUGIA');
    }

    public function updatedselectpespec()
    {
        $this->servicios = null;
        $this->espec = null;
        
        if ($this->selectpespec) {
            $this->servicios = servicios::where('id_pservicios', $this->selectpespec)
                ->where('estado', '=', true)
                ->orderBy('servnomb', 'asc')
                ->get();
        }
    }
    
    public function agendar()
    {
        // Evitar doble envío: si ya está procesando, no ejecutar de nuevo
        if ($this->procesando) {
            return;
        }
        $this->procesando = true;

        // SEGURIDAD: Siempre usar Auth::user()->id, nunca confiar en $this->pacid del frontend
        $userId = Auth::user()->id;

        // BLOQUEO ATÓMICO: previene que peticiones AJAX paralelas (doble click,
        // reintentos del navegador, etc.) ejecuten agendar() concurrentemente.
        // El flag $procesando no es suficiente: cada request Livewire hidrata su
        // propio estado desde el snapshot del cliente, por lo que dos requests
        // disparados casi al tiempo verían $procesando=false.
        $lock = Cache::lock('solicitar_cita_user_' . $userId, 30);
        if (! $lock->get()) {
            $this->procesando = false;
            $this->emit('alertError', 'Ya estamos procesando una solicitud suya. Por favor espere unos segundos.');
            return;
        }

        try {
            // Anti-duplicado por ventana temporal: bloquea cualquier solicitud
            // del mismo paciente creada en los últimos 30 segundos, sin importar
            // la especialidad. Esto evita ráfagas de duplicados como las
            // observadas con sub-especialidades de Ortopedia.
            $reciente = solicitudes::where('pacid', $userId)
                ->where('created_at', '>=', now()->subSeconds(30))
                ->exists();
            if ($reciente) {
                $this->emit('alertError', 'Ya registramos una solicitud suya recientemente. Espere unos segundos antes de enviar otra.');
                return;
            }

            // Validación adicional: evitar duplicados por usuario, especialidad
            // y estado pendiente en el mismo día.
            $existe = solicitudes::where('pacid', $userId)
                ->where('espec', $this->espec)
                ->where('estado', 'Pendiente')
                ->whereDate('created_at', now()->toDateString())
                ->exists();
            if ($existe) {
                $this->emit('alertError', 'Ya existe una solicitud pendiente para esta especialidad hoy.');
                return;
            }

        if($this->espec == 1 || $this->espec == 491 || $this->espec == 4){

            $this->validate([
                'nombres'       => 'required',
                'pacid'         => 'required',
                'apellido1'     => 'required',
                'correo'        => 'required|email',
                'espec'         => 'required',
                /* 'autorizacion'  => 'mimes:pdf,jpg,png', */
                'ordenMedica'   => 'required|mimes:pdf,jpg,png|max:1900',
                'historia'      => 'required|mimes:pdf,jpg,png|max:1900',
                'pacdocid'      => 'required|mimes:pdf,jpg,png|max:1900',
                'observacion'   => 'max:255',
                'soporte_patologia'       => 'required|mimes:pdf,jpg,png|max:1900',
            ]); 
        }else{
            $this->validate([
                'nombres'       => 'required',
                'pacid'         => 'required',
                'apellido1'     => 'required',
                'correo'        => 'required|email',
                'espec'         => 'required',
                /* 'autorizacion'  => 'mimes:pdf,jpg,png', */
                'ordenMedica'   => 'required|mimes:pdf,jpg,png|max:1900',
                'historia'      => 'required|mimes:pdf,jpg,png|max:2000',
                'pacdocid'      => 'required|mimes:pdf,jpg,png|max:2000',
                'observacion'   => 'max:255',
            ]); 
        }
        
        try {
            // 1. Documentos de la solicitud: campo en BD => [prefijo, archivo, nombre].
            //    Los prefijos por tipo de documento evitan la sobreescritura cuando el usuario
            //    sube archivos con el mismo nombre en campos diferentes. En S3 el nombre se
            //    limpia (sin tildes ni espacios); el original queda en los metadatos del archivo.
            $documentos = [];
            foreach ([
                'pachis'            => ['HC', $this->historia],
                'pacordmed'         => ['OM', $this->ordenMedica],
                'pacdocid'          => ['DI', $this->pacdocid],
                'pacauto'           => ['AU', $this->autorizacion],
                'soporte_patologia' => ['SP', $this->soporte_patologia],
            ] as $campo => [$prefijo, $archivo]) {
                if ($archivo) {
                    $original = $archivo->getClientOriginalName();
                    $nombre = $prefijo . '_' . (Archivos::usaS3() ? Archivos::nombreSeguro($original) : $original);
                    $documentos[$campo] = [$prefijo, $archivo, $nombre];
                }
            }

            // 2. Crear registro en BD con solnum atómico
            //    Paso 1: Insertar registro con rutas temporales
            //    Paso 2: Después de obtener el ID autoincremental, actualizar las rutas reales
            $sol = DB::transaction(function () use ($userId) {
                // Obtener el siguiente solnum con bloqueo para evitar duplicados
                $ultimoSolnum = solicitudes::where('pacid', $userId)
                    ->lockForUpdate()
                    ->max('solnum');
                $numero = ($ultimoSolnum ?? 0) + 1;

                // Crear el registro con rutas temporales (se actualizan después con el ID real)
                return solicitudes::create([
                    'pacid'                 => $userId,
                    'espec'                 => $this->espec,
                    'estado'                => 'Pendiente',
                    'solnum'                => $numero,
                    'pachis'                => 'pendiente',
                    'pacordmed'             => 'pendiente',
                    'pacauto'               => null,
                    'codigo_autorizacion'   => $this->codigo_autorizacion,
                    'pacdocid'              => 'pendiente',
                    'pacobs'                => $this->observacion,
                    'soporte_patologia'     => null,
                ]);
            });

            // 3. Usar el ID autoincremental (único y nunca se repite) para la carpeta de archivos
            //    Esto evita colisiones cuando una solicitud es eliminada y se crea otra.
            //    En S3 (lo normal) la carpeta lleva el número de documento del paciente:
            //    solicitudes/{documento}/solicitud_{id}. Con ARCHIVOS_DISCO=local se usa la
            //    carpeta de siempre en public/: Documentos/usuario{id}/solicitud_{id}.
            $usuario = Auth::user();
            $carpetaS3 = 'solicitudes/' . Archivos::carpetaUsuario($usuario) . '/solicitud_' . $sol->id;
            $rutaBase = 'Documentos/usuario' . $userId . '/solicitud_' . $sol->id;

            // 4. Almacenar los archivos y 5. actualizar el registro con sus rutas definitivas.
            //    Si S3 falla, Archivos::guardar() los deja en el disco del servidor ($rutaBase)
            //    y la solicitud se crea igual (ARCHIVOS_RESPALDO_LOCAL). Si ni así se puede
            //    guardar alguno, se deshace todo: se borran los ya guardados y la solicitud,
            //    para que no quede una solicitud con documentos faltantes o rutas 'pendiente'.
            //    El paciente ve el error y reintenta.
            $rutas = ['pacauto' => null, 'soporte_patologia' => null];
            try {
                foreach ($documentos as $campo => [$prefijo, $archivo, $nombre]) {
                    $rutas[$campo] = Archivos::guardar($archivo, $carpetaS3, $nombre, Archivos::metadatosDe($usuario, [
                        'solicitud-id'       => $sol->id,
                        'solicitud-numero'   => $sol->solnum,
                        'paciente-id'        => $userId,
                        'paciente-documento' => $usuario->ndocumento,
                        'tipo-documento'     => $prefijo,
                    ]), 'upload', $rutaBase);
                }

                $sol->update($rutas);
            } catch (\Throwable $e) {
                foreach ($rutas as $ruta) {
                    Archivos::eliminar($ruta);
                }
                $sol->delete();
                throw $e;
            }

                    // Verificación de integridad tras crear solicitud
                    try {
                        $output = shell_exec('php '.base_path('verificar_integridad_solicitudes.php'));
                        if (strpos($output, 'Errores') !== false) {
                            \Log::warning('Verificación de integridad detectó errores tras crear solicitud', ['output' => $output]);
                        }
                    } catch (\Throwable $e) {
                        \Log::error('Error al ejecutar verificación de integridad', ['error' => $e->getMessage()]);
                    }

            \Log::info('Solicitud creada exitosamente', [
                'pacid' => $userId,
                'solnum' => $sol->solnum,
                'id' => $sol->id,
                'rutas' => array_filter($rutas),
            ]);

            $this->emit('alertSuccessCita', 'Solicitud #' . $sol->solnum . ' enviada satisfactoriamente.');

            // 7. Limpiar el formulario para evitar reenvíos con datos viejos
            $this->resetFormulario();

        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e; // Re-lanzar excepciones de validación para que Livewire las maneje
        } catch (\Throwable $th) {
            // El código se muestra al usuario y queda en el log: con él se encuentra el detalle
            // técnico en storage/logs/laravel.log ("Error al crear solicitud").
            $referencia = now()->format('His') . '-' . strtoupper(Str::random(4));
            $esAlmacenamiento = $th instanceof ErrorAlmacenamiento;

            \Log::error('Error al crear solicitud', [
                'referencia' => $referencia,
                'pacid' => $userId,
                'error' => $th->getMessage(),
                'tipo' => get_class($th),
                'causa' => $esAlmacenamiento ? Archivos::describirError($th) : null,
                'archivo' => $th->getFile(),
                'linea' => $th->getLine(),
            ]);
            $this->emit('alertError', ($esAlmacenamiento
                ? 'No fue posible guardar los documentos adjuntos. Por favor intente nuevamente en unos minutos.'
                : 'Ocurrió un error al crear la solicitud. Por favor intente nuevamente.')
                . ' (Código: ' . $referencia . ')');
        } finally {
            $this->procesando = false; // Liberar la bandera siempre
        }
        } finally {
            // Liberar el lock atómico y la bandera al terminar (éxito o error,
            // incluso si la validación de Livewire lanza excepción)
            $this->procesando = false;
            optional($lock)->release();
        }
    }

    /**
     * Limpiar el formulario después de crear una solicitud exitosa.
     * Evita reenvíos accidentales con datos/archivos de la solicitud anterior.
     */
    private function resetFormulario()
    {
        $this->reset([
            'selectsede', 'selectpespec', 'espec',
            'historia', 'ordenMedica', 'pacdocid', 'autorizacion',
            'soporte_patologia', 'observacion', 'codigo_autorizacion',
            'codigo',
        ]);
        $this->servicios = null;
        $this->pservicios = null;
    }
}