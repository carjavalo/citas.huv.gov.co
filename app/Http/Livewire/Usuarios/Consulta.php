<?php

namespace App\Http\Livewire\Usuarios;

use App\Models\eps;
use App\Models\tipo_identificacion;
use App\Models\User;
use App\Models\Sede;
use App\Models\Pservicio;
use App\Support\CatalogoPermisos;
use App\Support\RolesAsignables;
use Livewire\Component;
use Spatie\Permission\Models\Role;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Hash;
use Livewire\WithPagination;

class Consulta extends Component
{
    use AuthorizesRequests;
    use WithPagination;

    /** Al cerrar el módulo de importación la tabla debe mostrar los usuarios creados. */
    protected $listeners = ['usuariosImportados' => '$refresh'];

    public $modal = false; //Encargada de la modal
    public $usu_id, $nombres, $apellido1, $apellido2, $email, $usu_rol, $usu_eps, $tdoc, $ndoc, $telefono1, $telefono2; //Datos del usuario para editar
    public $aseguradoras; //Almacena las eps
    public $tipos_identificacion;
    public $apellidos1 = '';
    public $nombre= '';
    public $identificacion ='';
    public $correo_verificado = false;
    
    // Propiedades para sede y pservicio (solo rol Consultor)
    public $sedes = [];
    public $pservicios = [];
    public $usu_sede;
    public $usu_pservicio;

    // Nueva contraseña del usuario (permiso admin.usuarios.cambiar_password, Gestor de permisos)
    public $nueva_password;

    public function updatingIdentificacion()
    {
        $this->resetPage();
    }

    public function updatingNombre()
    {
        $this->resetPage();
    }

    public function updatingApellidos1()
    {
        $this->resetPage();
    } 

    public function mount()
    {
        $this->authorize('admin.usuarios.consult');
    }
    public function render() 
    {
        // Construir la consulta base de usuarios
        $query = User::select(['id','name','apellido1','apellido2','email','ndocumento'])
            ->whereRaw('LOWER(name) LIKE ?', ['%' . strtolower($this->nombre) .'%'])
            ->whereRaw('LOWER(apellido1) LIKE ?', ['%' . strtolower($this->apellidos1) .'%'])
            ->where('ndocumento','like','%'.$this->identificacion.'%');
        
        // Si el usuario actual NO es Super Admin, excluir usuarios con rol Super Admin
        if (!auth()->user()->hasRole('Super Admin')) {
            $query->whereDoesntHave('roles', function($q) {
                $q->where('name', 'Super Admin');
            });
        }
        
        return view('livewire.usuarios.consulta', [
            'usuarios'  => $query->orderBy('name','asc')->paginate(10),           
            'roles'     => $this->getRolesVisibles(),
            'rolesConSede' => Role::where('requiere_sede', true)->pluck('name')->all(),
        ]);


    }










    public function abrirModal()
    {
        $this->modal = true;
    }

    public function cerrarModal()
    {
        $this->reset();
        $this->modal = false;
    }

    /**
     * Roles que el usuario puede asignar. Se configuran por rol en el
     * Gestor de permisos (sección "Roles que puede asignar").
     */
    /** El rol trabaja con sede y servicio (se configura en Gestión Roles). */
    private function rolRequiereSede($nombre): bool
    {
        return Role::where('name', $nombre)->where('requiere_sede', true)->exists();
    }

    /**
     * Quién restablece contraseñas se decide en el Gestor de permisos
     * (Consultar usuarios → "Cambiar contraseña de usuarios"). La contraseña
     * de un Super Admin solo la puede cambiar otro Super Admin.
     */
    public function getPuedeCambiarPasswordProperty(): bool
    {
        $actual = auth()->user();
        if (!$actual || !$actual->can('admin.usuarios.cambiar_password')) {
            return false;
        }
        if ($actual->hasRole(CatalogoPermisos::SUPER_ADMIN)) {
            return true;
        }

        return $this->usu_id
            && !User::where('id', $this->usu_id)
                ->whereHas('roles', function ($q) {
                    $q->where('name', CatalogoPermisos::SUPER_ADMIN);
                })
                ->exists();
    }

    private function getRolesVisibles()
    {
        return RolesAsignables::paraUsuario(auth()->user());
    }

    public function editar($id) //Esta función inicializa variables para mostrar en la modal
    {
        $usuario                        = User::where('id','=',$id)->first(['id','name','apellido1','apellido2','email','eps','tdocumento','ndocumento','telefono1','telefono2','sede_id','pservicio_id','email_verified_at']);
        if (!$usuario) {
            $this->emit('alertError', 'No se encontró el usuario.');
            return;
        }
        $this->usu_id                   = $usuario->id;
        $this->nombres                  = $usuario->name; 
        $this->apellido1                = $usuario->apellido1;
        $this->apellido2                = $usuario->apellido2;
        $this->email                    = $usuario->email; 
        $this->usu_rol                  = optional($usuario->roles->first())->name ?? 'Sin rol';
        $this->usu_eps                  = $usuario->eps;
        // Solo eps activas; se conserva la eps actual del usuario aunque esté inactiva
        // para no perder el valor ya asignado al guardar.
        $this->aseguradoras             = eps::activas()
                                            ->when($usuario->eps, function ($query) use ($usuario) {
                                                $query->orWhere('id','=',$usuario->eps);
                                            })
                                            ->orderBy('nombre','asc')
                                            ->get();
        $this->tipos_identificacion     = tipo_identificacion::all();
        $this->tdoc                     = $usuario->tdocumento;
        $this->ndoc                     = $usuario->ndocumento;
        $this->telefono1                = $usuario->telefono1;
        $this->telefono2                = $usuario->telefono2;
        $this->correo_verificado        = !is_null($usuario->email_verified_at);
        
        // Cargar sedes
        $this->sedes                    = Sede::where('estado', 1)->get();
        $this->usu_sede                 = $usuario->sede_id;
        $this->usu_pservicio            = $usuario->pservicio_id;
        
        // Cargar pservicios si hay sede seleccionada
        if ($this->usu_sede) {
            $this->pservicios = Pservicio::where('sede_id', $this->usu_sede)->get();
        }
        
        $this->abrirModal();
    }

    // Cuando cambia el rol, resetear sede y pservicio si no es Consultor, Coordinador o Administrador
    public function updatedUsuRol($value)
    {
        if ($this->rolRequiereSede($value)) {
            // Cargar sedes cuando se selecciona rol Consultor, Coordinador o Administrador
            $this->sedes = Sede::where('estado', 1)->get();
        } else {
            $this->usu_sede = null;
            $this->usu_pservicio = null;
            $this->pservicios = [];
            $this->sedes = [];
        }
    }

    // Cuando cambia la sede, cargar pservicios correspondientes
    public function updatedUsuSede($value)
    {
        $this->usu_pservicio = null;
        if ($value) {
            $this->pservicios = Pservicio::where('sede_id', $value)->get();
        } else {
            $this->pservicios = [];
        }
    }

    public function actualizar()
    {
        $this->authorize('admin.usuarios.update');
        $this->validate([
            'nombres'      => 'required',
            'apellido1' => 'required',
            'email'     => 'required|email',
            'usu_rol'       => 'required',
            'telefono1' => 'required|numeric|digits_between:7,12',
            'telefono2' => 'nullable|numeric|digits_between:7,12',
        ], [
            'telefono1.required'        => 'El teléfono es obligatorio.',
            'telefono1.numeric'         => 'El teléfono solo puede contener números.',
            'telefono1.digits_between'  => 'Comprueba que el número sea válido.',
            'telefono2.numeric'         => 'El teléfono solo puede contener números.',
            'telefono2.digits_between'  => 'Comprueba que el número sea válido.',
        ]);

        if ($this->puedeCambiarPassword && filled($this->nueva_password)) {
            $this->validate([
                'nueva_password' => 'min:8',
            ], [
                'nueva_password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            ]);
        }

        try {
                // Validar permisos de asignación de roles
                if (!$this->getRolesVisibles()->contains('name', $this->usu_rol)) {
                    $this->emit('alertError', 'No tiene permisos para asignar el rol ' . $this->usu_rol . '.');
                    return;
                }

                $user = User::find($this->usu_id);
                $currentRole = optional($user->roles->first())->name;
                if ($currentRole) {
                    $user->removeRole($currentRole);
                }
                $user->assignRole($this->usu_rol);
                // Si es Consultor, Coordinador o Administrador, guardar sede y pservicio; si no, limpiarlos
                $conSede = $this->rolRequiereSede($this->usu_rol);
                $sedeId = $conSede ? ($this->usu_sede ?: null) : null;
                $pservicioId = $conSede ? ($this->usu_pservicio ?: null) : null;
                
                $user->update([
                    'name'          => $this->nombres,
                    'apellido1'     => $this->apellido1,
                    'apellido2'     => $this->apellido2,
                    'email'         => strtolower(trim($this->email)),
                    'eps'           => $this->usu_eps,
                    'tdocumento'    => $this->tdoc,
                    'ndocumento'    => $this->ndoc,
                    'telefono1'     => trim($this->telefono1),
                    'telefono2'     => filled($this->telefono2) ? trim($this->telefono2) : null,
                    'sede_id'       => $sedeId,
                    'pservicio_id'  => $pservicioId,
                ]);

                if ($this->puedeCambiarPassword && filled($this->nueva_password)) {
                    User::where('id', $this->usu_id)->update([
                        'password' => Hash::make($this->nueva_password),
                    ]);
                }

            $this->reset();
            $this->emit('alertSuccess','Usuario editado con éxito.');  
        } catch (\Throwable $th) {
            $this->emit('alertError','Error: '.$th.'');
        }
    }

    public function eliminar($id)
    {
        // Quién elimina usuarios se decide en el Gestor de permisos
        if (!auth()->user()->can('admin.usuarios.eliminar')) {
            $this->emit('alertError', 'No tiene permisos para eliminar usuarios.');
            return;
        }

        try {
            $usuario = User::find($id);
            
            if (!$usuario) {
                $this->emit('alertError', 'Usuario no encontrado.');
                return;
            }

            // No permitir eliminar al propio usuario
            if ($usuario->id === auth()->user()->id) {
                $this->emit('alertError', 'No puede eliminar su propio usuario.');
                return;
            }

            // Eliminar el usuario
            $usuario->delete();
            
            $this->emit('alertSuccess', 'Usuario eliminado con éxito.');
        } catch (\Throwable $th) {
            $this->emit('alertError', 'Error al eliminar usuario: ' . $th->getMessage());
        }
    }

    public function autorizarVerificacionCorreo()
    {
        // Quién autoriza la verificación se decide en el Gestor de permisos.
        if (!auth()->user()->can('admin.usuarios.verificar_correo')) {
            $this->emit('alertError', 'No tiene permisos para autorizar la verificación de correo.');
            return;
        }

        try {
            $user = User::find($this->usu_id);

            if (!$user) {
                $this->emit('alertError', 'Usuario no encontrado.');
                return;
            }

            $correoNormalizado = strtolower(trim($user->email));

            if ($user->hasVerifiedEmail()) {
                if ($user->email !== $correoNormalizado) {
                    User::where('id', $this->usu_id)->update([
                        'email' => $correoNormalizado,
                    ]);
                    $this->email = $correoNormalizado;
                }

                $this->correo_verificado = true;
                $this->emit('alertSuccess', 'El correo del usuario ya estaba verificado.');
                return;
            }

            User::where('id', $this->usu_id)->update([
                'email' => $correoNormalizado,
                'email_verified_at' => now(),
            ]);

            $this->email = $correoNormalizado;
            $this->correo_verificado = true;

            $this->emit('alertSuccess', 'Correo verificado con éxito.');
        } catch (\Throwable $th) {
            $this->emit('alertError', 'Error al verificar el correo: ' . $th->getMessage());
        }
    }
}
