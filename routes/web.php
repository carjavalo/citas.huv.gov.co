<?php
use App\Models\Pservicio;
use App\Models\solicitudes;
use Illuminate\Support\Facades\Route;
use App\Http\Livewire\Citas\Consulta as CitasUsuario;
use App\Http\Livewire\Citas\ConsultaGeneral as ConsultarCitas;
use App\Http\Livewire\Citas\Solicitar as SolicitarCita;
use App\Http\Livewire\Usuarios\Consulta as UsuariosConsulta;
use App\Http\Livewire\Usuarios\Registro as UsuariosRegistro;
use App\Http\Livewire\Eps\Consulta as ConsultarEps;
use App\Http\Livewire\Configuracion\Home as Configuracion;
use App\Http\Livewire\GodsonRequestComponent;
use App\Http\Livewire\Reporte\Agente\Procesado;
use App\Http\Controllers\reportecitas;
use App\Http\Controllers\servicioscontroller;
use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\ArchivoPublicoController;
use App\Http\Controllers\CitacionConfirmacionController;
use App\Http\Livewire\Servicios\Consulta as ConsultarServicios;
use App\Http\Livewire\Sedes\Consulta as ConsultarSedes;
use App\Http\Livewire\Pservicios\Consulta as ConsultarPservicios;
use App\Http\Livewire\Especialidades\Consulta as ConsultarEspecialidades;
use App\Http\Livewire\Campanas\Consulta as ConsultarCampanas;
use App\Http\Livewire\MensajesMasivos\Consulta as ConsultarMensajesMasivos;
use App\Http\Livewire\MensajesMasivos\Informe as InformeMensajesMasivos;
use App\Http\Livewire\Roles\Consulta as ConsultarRoles;
use App\Http\Livewire\Permisos\Gestor as GestorPermisos;
use App\Http\Livewire\Roles\Gestion as GestionRoles;
use App\Http\Livewire\Operando\Consulta as OperandoConsulta;
use Illuminate\Support\Facades\Auth;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// (Se quitaron las rutas públicas de prueba /prueba-s3, que listaba el bucket, y /prueba, que devolvía
// todas las solicitudes sin pedir ingreso. La conexión con S3 se prueba con: php artisan archivos:probar-s3)

Route::get('/registro', UsuariosRegistro::class)->name('registro');

// Público: el paciente llega desde el botón "Ir a confirmar" del correo de Mensajes Masivos.
Route::get('/citacion/{token}', [CitacionConfirmacionController::class, 'mostrar'])
    ->where('token', '[A-Za-z0-9]{1,64}')->middleware('throttle:citacion')->name('citacion.confirmar');
Route::post('/citacion/{token}', [CitacionConfirmacionController::class, 'responder'])
    ->where('token', '[A-Za-z0-9]{1,64}')->middleware('throttle:citacion')->name('citacion.responder');

// Archivos del disco "public" (Campañas: imágenes, videos y PDF) cuando el servidor no tiene el enlace
// public/storage. Con el enlace creado (php artisan storage:link) el servidor web los entrega sin pasar por aquí.
// Sin el grupo "web": no abre sesión ni registra actividad en cada petición de imagen o video.
Route::get('/storage/{path}', [ArchivoPublicoController::class, 'mostrar'])
    ->where('path', '.*')->withoutMiddleware('web')->name('storage.publico');

// Archivos de Campañas guardados en Amazon S3: redirige a un enlace temporal de S3.
Route::get('/campanas/archivo/{campana}/{tipo}', [ArchivoPublicoController::class, 'campana'])
    ->where(['campana' => '[0-9]+', 'tipo' => 'imagen|video|pdf'])
    ->withoutMiddleware('web')->name('campanas.archivo');

// Ruta para capturar accesos directos a /Documentos/* (URLs antiguas o directas)
Route::get('/Documentos/{path}', [DocumentoController::class, 'verDirecto'])->where('path', '.*')->middleware(['auth:sanctum', 'verified']);


Route::middleware(['auth:sanctum', 'verified'])->group(function () {

    // Ruta para visualizar documentos con espacios y caracteres especiales
    Route::get('/documento/ver/{path}', [DocumentoController::class, 'ver'])->name('documento.ver')->where('path', '.*');

    Route::get('/consulta/mis-solicitudes',     CitasUsuario::class)->name('cita.consulta');
    Route::get('/consulta/solicitudes',         ConsultarCitas::class)->name('cita.consultas');/* ******* */
    Route::get('/solicitar',                    SolicitarCita::class)->name('cita.solicitar');
    Route::get('/usuarios/consulta',            UsuariosConsulta::class)->name('usuarios.consulta');
    Route::get('/configuracion/eps/consulta',   ConsultarEps::class )->name('configuracion.eps.consulta');
    Route::get('/configuracion/servicios/consulta', ConsultarServicios::class)->name('configuracion.servicios');
    Route::get('/configuracion/sedes/consulta', ConsultarSedes::class)->name('configuracion.sedes');
    Route::get('/configuracion/pservicios/consulta', ConsultarPservicios::class)->name('configuracion.pservicios');
    Route::get('/configuracion/especialidades/consulta', ConsultarEspecialidades::class)->name('configuracion.especialidades');
    Route::get('/configuracion/campanas/consulta', ConsultarCampanas::class)->name('configuracion.campanas');
    // El acceso a cada opción lo gobierna el Gestor de permisos (permisos de Spatie).
    Route::get('/configuracion/mensajes-masivos/consulta', ConsultarMensajesMasivos::class)->name('configuracion.mensajes-masivos')->middleware('can:admin.mensajes_masivos.consultar');
    Route::get('/configuracion/mensajes-masivos/informe', InformeMensajesMasivos::class)->name('configuracion.mensajes-masivos.informe')->middleware('can:admin.mensajes_masivos.consultar');
    Route::get('/configuracion/roles/consulta',ConsultarRoles::class)->name('configuracion.roles');
    Route::get('/configuracion/gestion-roles', GestionRoles::class)->name('configuracion.gestion-roles')->middleware('can:admin.roles.gestionar');
    // Gestor de permisos: no es asignable, quien lo use podría darse cualquier permiso.
    Route::get('/configuracion/permisos', GestorPermisos::class)->name('configuracion.permisos')->middleware('role:Super Admin');
    Route::get('/configuracion/mantenimiento',  \App\Http\Livewire\Configuracion\MaintenanceMode::class)->name('configuracion.mantenimiento')->middleware('can:admin.mantenimiento.gestionar');
    Route::get('/operando/sql', OperandoConsulta::class)->name('operando.sql');
    Route::get('reporte/solicitudes/general', Procesado::class)->name('reporte.solicitudes.procesado');
    Route::get('obstetricia', GodsonRequestComponent::class)->name('obstetricia');
    Route::get('/reporte/especialidades', function() { return view('reporte.especialidades'); })->name('reporte.especialidades')->middleware('can:admin.reporte.especialidades');
    Route::get('/reporte/ingresos', \App\Http\Livewire\Reporte\Ingresos::class)->name('reporte.ingresos')->middleware('can:admin.reporte.ingresos');

    //rutas para gestionar servicios
    Route::get('/reportecitas/export', [reportecitas::class, 'reportecitasExport'])->name('reporte.solicitudes.reportecitas')->middleware('can:admin.reporte.citas');
    Route::middleware('can:admin.gestionar_servicios')->group(function () {
        Route::get('modulo/servicios/servicios', [servicioscontroller::class,'index'])->name('list_servicios');
        Route::get('modulo/servicios/create_servicios', [servicioscontroller::class,'create'])->name('create_servicios');
        Route::post('modulo/servicios/store_servicios', [servicioscontroller::class,'store'])->name('store_servicios');
        Route::get('modulo/servicios/vista_servicios/{id}', [servicioscontroller::class,'show'])->name('vista_servicios');
        Route::get('modulo/servicios/edit_servicios/{id}', [servicioscontroller::class,'edit'])->name('edit_servicios');
        Route::put('modulo/servicios/save_servicios/{id}', [servicioscontroller::class,'update'])->name('save_servicios');
    });
    //rutas para agendascitas
    Route::middleware('can:admin.agenda.consultar')->group(function () {
        Route::get('modulo/AgendaCitas/menuagenda', 'App\Http\Controllers\agendarController@index')->name('menuagenda');
        Route::get('modulo/AgendaCitas/usuarios/usuagenda', 'App\Http\Controllers\usuagendaController@index')->name('usuagenda');
        Route::get('modulo/AgendaCitas/usuarios/usuagenda', [App\Http\Controllers\usuagendaController::class,'index'])->name('usuarios_agenda');
        Route::get('modulo/AgendaCitas/usuarios/crearusuagenda', [App\Http\Controllers\usuagendaController::class,'create'])->name('crea_usuarios_agenda');
        Route::post('modulo/AgendaCitas/usuarios/crearusuagenda', [App\Http\Controllers\usuagendaController::class,'store'])->name('store_usuarios_agenda');
        Route::get('modulo/AgendaCitas/usuarios/{id}', [App\Http\Controllers\usuagendaController::class,'show'])->name('show_usuarios_agenda');
    });
   
   
   
});


/*Route::get('/roporte2', [reportecitas::class, 'metodo'] );

route::get('/reportecitas/export', [reportecitas::class, 'reportecitasExport'])->name('reporte.solicitudes.reportecitas');
Route::get('modulo/servicios/servicios', [servicioscontroller::class,'index'])->name('list_servicios');
Route::get('modulo/servicios/create_servicios', [servicioscontroller::class,'create'])->name('create_servicios');
Route::post('modulo/servicios/store_servicios', [servicioscontroller::class,'store'])->name('store_servicios');
Route::get('modulo/servicios/vista_servicios/{id}', [servicioscontroller::class,'show'])->name('vista_servicios');
Route::get('modulo/servicios/edit_servicios/{id}', [servicioscontroller::class,'edit'])->name('edit_servicios');
Route::put('modulo/servicios/save_servicios/{id}', [servicioscontroller::class,'update'])->name('save_servicios');*/

//rutas para citas
//Route::get('modulo/AgendaCitas/menuagenda', 'App\Http\Controllers\agendarController@index')->name('menuagenda');
//Route::get('modulo/AgendaCitas/menuagenda', [agendarController::class,'index'])->name('menuagenda');






Route::middleware(['auth:sanctum', 'verified'])->get('/', function () {
    if (Auth::user()->hasRole('Hospital'))
        return redirect()->to('obstetricia');
    return view('dashboard');
})->name('dashboard');


// Solución para error "MethodNotAllowedHttpException" en logout (GET en vez de POST)
// Esto permite cerrar sesión simplemente visitando /logout o /cerrar sesión
Route::get('/logout', function() {
    Auth::logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();
    return redirect('/');
})->name('logout.get');

Route::get('/cerrar sesión', function() {
    Auth::logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();
    return redirect('/');
});

require_once __DIR__ . '/jetstream.php';