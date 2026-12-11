<?php

namespace App\Imports\personal;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use App\Models\personal\PersonalModel;
use App\Models\personal\AreatrabajoModel;
use App\Models\personal\CarteraModel;
use App\Models\personal\CargoModel;
use App\Models\personal\NominaModel;
use App\Models\personal\LibranzasModel;
use App\Models\personal\ZonaTransporte;
use App\Models\personal\SkillModels;
use App\Models\personal\BlacklistModel;
use App\Models\personal\CentroCostoAsignadoModel;
use App\Models\personal\BancosModels;
use App\Models\personal\ParentescoModel;
use App\Models\personal\PatologiasModel;
use App\Models\personal\HistoricoPersonalModel;
use App\Models\personal\SedeModel;
use App\Models\personal\MotivosEgresosModel;
use App\Models\personal\EstatusModel;
use App\Models\EstadosModel;
use App\Models\CiudadesModel;

use App\Http\Controllers\PoliceEstructure;
use App\libs\ApiCheckautoservicios;
use App\Exceptions\ValidateAditionals;

use Maatwebsite\Excel\Concerns\Importable;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;
use jeremykenedy\LaravelLogger\App\Http\Traits\ActivityLogger;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Carbon\Carbon;

class UpdatePersonalImport implements ToCollection, WithHeadingRow, WithValidation, SkipsEmptyRows
{
    use Importable;
    use ActivityLogger;

    private const GERENTE_CARGO_IDS = [
        1, 2, 3, 27, 59, 60, 61, 62, 63, 64, 68, 69, 70, 71, 72, 73, 74, 75, 76, 77, 78, 90, 91,
    ];

    private const ESPECIAL_CECO_SKILL_IDS = [
        '30540' => 21,
        '00001' => 19,
        '30574' => 20,
    ];

    protected array $nacademicos = [];
    protected array $horariolab = [];
    protected array $contractual = [];
    protected array $parentesco = [];
    protected array $patologias = [];

    // Catálogos normalizados en memoria (evita consultas N+1 en rules() y collection())
    private array $nivelAcademicoMap = [];
    private array $horarioOperativoMap = [];
    private array $contractualMap = [];
    private array $estatusCargoMap = [
        'periodo de prueba' => 1,
        'encargado'         => 2,
        'titular'           => 3,
    ];
    private array $jornadaMap = [
        '8 horas' => 1,
        '6 horas' => 2,
    ];
    private array $horarioTransporteMap = [
        'am'    => 1,
        'pm'    => 2,
        'ambos' => 3,
    ];
    private array $estatusCarnetMap = [
        'impreso'    => 1,
        'extraviado' => 2,
        'no impreso' => 3,
    ];

    private array $parentescosByName = [];
    private array $patologiaColumns = [];
    private array $blacklistCedulas = [];
    private array $zonasTransporte = [];
    private array $nominas = [];
    private array $cargos = [];
    private array $bancos = [];
    private array $libranzas = [];
    private array $sedes = [];
    private array $estados = [];
    private array $ciudades = [];
    private array $estatusList = [];
    private array $motivosEgreso = [];

    private array $areasByName = [];
    private array $areasActivasByName = [];
    private array $carterasActivasSet = [];
    private array $carterasByAreaAndName = [];
    private array $skillsActivosByName = [];
    private array $skillsByCarteraAndName = [];
    private array $skillsByCeco = [];
    private array $skillsById = [];

    // Caché por cédula para validaciones repetitivas (gerentes, supervisores, empleados)
    private array $personalValidationCache = [];

    // Permisos del usuario autenticado (calculados una sola vez)
    private $authUser;
    private bool $canEditCecos = false;
    private bool $canBypassBlock = false;
    private $nivelPermisos = false;
    private array $authorizedAreas = [];
    private array $authorizedSkills = [];
    private int $diasParaRecontratar = 90;
    private int $diasContrato1 = 90;

    public function __construct()
    {
        $this->nacademicos = config('app.especialidad', []);
        $this->horariolab = config('app.horariolaboral', []);
        $this->contractual = config('app.contractual', []);
        $this->diasParaRecontratar = (int) config('app.diaspararecontratar', 90);
        $this->diasContrato1 = (int) config('app.contrato1', 90);

        $this->loadConfigMaps();
        $this->loadCatalogs();
        $this->loadUserPermissions();
    }

    private function loadConfigMaps(): void
    {
        foreach ($this->nacademicos as $id => $label) {
            $this->nivelAcademicoMap[$this->normalize($label)] = (int) $id;
        }
        // Alias histórico utilizado en plantillas ("LIC." vs "LIC")
        if (isset($this->nivelAcademicoMap['lic']) && !isset($this->nivelAcademicoMap['lic.'])) {
            $this->nivelAcademicoMap['lic.'] = $this->nivelAcademicoMap['lic'];
        }

        foreach ($this->horariolab as $id => $label) {
            $this->horarioOperativoMap[$this->normalize($label)] = (int) $id;
        }

        foreach ($this->contractual as $id => $label) {
            $this->contractualMap[$this->normalize($label)] = (int) $id;
        }
        // Mantener soporte para "Abandono" en actualización si se utiliza
        if (!isset($this->contractualMap['abandono'])) {
            $this->contractualMap['abandono'] = 6;
        }
    }

    private function loadCatalogs(): void
    {
        $this->parentesco = ParentescoModel::pluck('id', 'parentesco')->toArray();
        foreach ($this->parentesco as $nombre => $id) {
            $this->parentescosByName[$this->normalize($nombre)] = (int) $id;
        }

        $this->patologias = PatologiasModel::pluck('id', 'patologia')->toArray();
        foreach ($this->patologias as $nombrePatologia => $patologiaId) {
            $colKey = Str::slug($nombrePatologia, '_');
            $this->patologiaColumns[] = [
                'id'     => (int) $patologiaId,
                'colKey' => $colKey,
                'obsKey' => 'observacion_' . $colKey,
            ];
        }

        foreach (BlacklistModel::pluck('cedula_empleado') as $cedula) {
            $key = trim((string) $cedula);
            if ($key !== '') {
                $this->blacklistCedulas[$key] = true;
            }
        }

        foreach (ZonaTransporte::select('id', 'zonatransporte')->where('estatus_id', 1)->get() as $zona) {
            $this->zonasTransporte[$this->normalize($zona->zonatransporte)] = (int) $zona->id;
        }

        foreach (NominaModel::select('id', 'nombre_nomina')->where('estatus_id', 1)->get() as $nomina) {
            $this->nominas[$this->normalize($nomina->nombre_nomina)] = (int) $nomina->id;
        }

        foreach (CargoModel::select('id', 'nombre_cargo')->where('estatus_id', 1)->get() as $cargo) {
            $this->cargos[$this->normalize($cargo->nombre_cargo)] = (int) $cargo->id;
        }

        foreach (BancosModels::select('id', 'bancos')->get() as $banco) {
            $this->bancos[$this->normalize($banco->bancos)] = (int) $banco->id;
        }

        foreach (LibranzasModel::select('id', 'libranzas')->where('estatus_id', 1)->get() as $libranza) {
            $this->libranzas[$this->normalize($libranza->libranzas)] = (int) $libranza->id;
        }

        foreach (SedeModel::select('nombre_sede')->where('active', 1)->get() as $sede) {
            $this->sedes[$this->normalize($sede->nombre_sede)] = $sede->nombre_sede;
        }

        foreach (EstadosModel::select('id', 'nombre_estado')->where('active', 1)->orderBy('id')->get() as $estado) {
            $this->estados[$this->normalize($estado->nombre_estado)] = (int) $estado->id;
        }

        foreach (CiudadesModel::select('id', 'ciudad')->orderBy('id')->get() as $ciudad) {
            $this->ciudades[$this->normalize($ciudad->ciudad)] = (int) $ciudad->id;
        }

        foreach (EstatusModel::select('id', 'estatus')->orderBy('id')->get() as $estatus) {
            $norm = $this->normalize($estatus->estatus);
            if (!isset($this->estatusList[$norm])) {
                $this->estatusList[$norm] = (int) $estatus->id;
            }
        }

        foreach (MotivosEgresosModel::select('id', 'descripcion')->orderBy('id')->get() as $motivo) {
            $norm = $this->normalize($motivo->descripcion);
            if (!isset($this->motivosEgreso[$norm])) {
                $this->motivosEgreso[$norm] = (int) $motivo->id;
            }
        }

        foreach (AreatrabajoModel::select('id', 'nombre_campana', 'estatus_id')->orderBy('id')->get() as $area) {
            $norm = $this->normalize($area->nombre_campana);
            if (!isset($this->areasByName[$norm])) {
                $this->areasByName[$norm] = (int) $area->id;
            }
            if ((int) $area->estatus_id === 1 && !isset($this->areasActivasByName[$norm])) {
                $this->areasActivasByName[$norm] = (int) $area->id;
            }
        }

        foreach (CarteraModel::select('id', 'nombre_cartera', 'area_trabajo_id', 'estatus_id')->orderBy('id')->get() as $cartera) {
            $norm = $this->normalize($cartera->nombre_cartera);
            $this->carterasActivasSet[$norm] = true;

            $areaId = (int) $cartera->area_trabajo_id;
            if (!isset($this->carterasByAreaAndName[$areaId][$norm])) {
                $this->carterasByAreaAndName[$areaId][$norm] = (int) $cartera->id;
            }
        }

        foreach (SkillModels::select('id', 'nombre_skill', 'cartera_id', 'cod_ceco', 'active')->orderBy('id')->get() as $skill) {
            $skillId = (int) $skill->id;
            $rawActive = (int) $skill->getRawOriginal('active');
            $norm = $this->normalize($skill->nombre_skill);

            $this->skillsById[$skillId] = [
                'id'         => $skillId,
                'cartera_id' => $skill->cartera_id !== null ? (int) $skill->cartera_id : null,
                'cod_ceco'   => $skill->cod_ceco,
            ];

            if ($rawActive === 1) {
                $this->skillsActivosByName[$norm][] = $skillId;
            }

            if ($skill->cartera_id !== null) {
                $carteraId = (int) $skill->cartera_id;
                if (!isset($this->skillsByCarteraAndName[$carteraId][$norm])) {
                    $this->skillsByCarteraAndName[$carteraId][$norm] = $skillId;
                }
            }

            $ceco = trim((string) ($skill->cod_ceco ?? ''));
            if ($ceco !== '' && !isset($this->skillsByCeco[$ceco])) {
                $this->skillsByCeco[$ceco] = [
                    'id'         => $skillId,
                    'cartera_id' => $skill->cartera_id !== null ? (int) $skill->cartera_id : null,
                ];
            }
        }
    }

    private function loadUserPermissions(): void
    {
        $this->authUser = env('DEV_USER_CHANGE', false)
            ? Auth::loginUsingId(env('OTHER_USER_ID'), true)
            : Auth::user();

        if (!$this->authUser) {
            return;
        }

        $this->canEditCecos = (bool) $this->authUser->hasPermission('personal.cecos.autorice');
        $this->canBypassBlock = (bool) $this->authUser->hasPermission(['personal.update.blockregistred']);
        $this->nivelPermisos = PoliceEstructure::VerifiedNivelPermissions($this->authUser);

        if (in_array($this->nivelPermisos, [3, 4], true)) {
            $permisos = $this->authUser->RelationPermisos()->get(['area_trabajo_id', 'skill_id']);
            $this->authorizedAreas = array_values(array_unique(array_map('intval', $permisos->pluck('area_trabajo_id')->filter()->toArray())));
            $this->authorizedSkills = array_values(array_unique(array_map('intval', $permisos->pluck('skill_id')->filter()->toArray())));
        } elseif ($this->nivelPermisos === 2) {
            $carterasPersonal = PoliceEstructure::PersonalForEstructure($this->authUser);
            $this->authorizedAreas = array_values(array_unique(array_map('intval', $carterasPersonal[0]->toArray())));
            $this->authorizedSkills = array_values(array_unique(array_map('intval', $carterasPersonal[2]->toArray())));
        }
    }

    private function normalize($value): string
    {
        return mb_strtolower(trim((string) $value), 'UTF-8');
    }

    private function hasValue($row, string $key): bool
    {
        return isset($row[$key]) && trim((string) $row[$key]) !== '';
    }

    private function findCatalogId(array $catalog, $value, bool $allowSubstring = false): ?int
    {
        $norm = $this->normalize($value);
        if ($norm === '') {
            return null;
        }

        if (isset($catalog[$norm])) {
            return $catalog[$norm];
        }

        if ($allowSubstring) {
            foreach ($catalog as $name => $id) {
                if (mb_strpos($name, $norm, 0, 'UTF-8') !== false) {
                    return $id;
                }
            }
        }

        return null;
    }

    private function parseExcelDate($value): ?string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            return Date::excelToDateTimeObject((float) $trimmed)->format('Y-m-d');
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d'] as $format) {
            try {
                $dt = Carbon::createFromFormat($format, $trimmed);
                if ($dt && $dt->format($format) === $trimmed) {
                    return $dt->format('Y-m-d');
                }
            } catch (\Throwable $e) {
                // Probar siguiente formato
            }
        }

        return null;
    }

    private function parseExcelTime($value): ?string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            return Date::excelToDateTimeObject((float) $trimmed)->format('H:i:s');
        }

        foreach (['H:i:s', 'H:i', 'g:i A', 'g:i:s A'] as $format) {
            try {
                $dt = Carbon::createFromFormat($format, strtoupper($trimmed));
                if ($dt) {
                    return $dt->format('H:i:s');
                }
            } catch (\Throwable $e) {
                // Probar siguiente formato
            }
        }

        return null;
    }

    private function getPersonalForValidation(string $cedula): ?PersonalModel
    {
        if (!array_key_exists($cedula, $this->personalValidationCache)) {
            $this->personalValidationCache[$cedula] = PersonalModel::select([
                'id',
                'cedula_empleado',
                'cargo_id',
                'situacion_contractual',
                'fecha_egreso',
            ])->where('cedula_empleado', $cedula)->first();
        }

        return $this->personalValidationCache[$cedula];
    }

    public function collection(Collection $rows)
    {
        $cantidad = $rows->count();
        if ($cantidad === 0) {
            throw new ValidateAditionals(['El archivo cargado no contiene registros para actualizar.']);
        }

        $validateAdd = [];

        // Recolectar cédulas y cuentas bancarias para consultas por lote (1 query en lugar de N)
        $cedulasEmpleado = [];
        $cedulasLideres = [];
        $cuentasPorFila = [];

        foreach ($rows as $row) {
            if ($this->hasValue($row, 'cedula_empleado')) {
                $cedulasEmpleado[] = trim((string) $row['cedula_empleado']);
            }
            foreach (['gerente_area', 'jefe_inmediato', 'jefe_inmediato_segundo'] as $liderCol) {
                if ($this->hasValue($row, $liderCol)) {
                    $cedulasLideres[] = trim((string) $row[$liderCol]);
                }
            }
            if ($this->hasValue($row, 'cuenta_bancaria')) {
                $cuentasPorFila[] = trim((string) $row['cuenta_bancaria']);
            }
        }

        // Prevalidar cuentas bancarias duplicadas en BD (1 sola consulta) y dentro del mismo archivo
        $cuentasExistentes = [];
        $cuentasUnicas = array_values(array_unique($cuentasPorFila));
        if (!empty($cuentasUnicas)) {
            $registrosCuenta = PersonalModel::select('cuenta_bancaria', 'cedula_empleado')
                ->whereIn('cuenta_bancaria', $cuentasUnicas)
                ->get();

            foreach ($registrosCuenta as $reg) {
                $cuentasExistentes[trim((string) $reg->cuenta_bancaria)][] = trim((string) $reg->cedula_empleado);
            }
        }

        $cuentasEnArchivo = [];

        foreach ($rows as $key => $row) {
            $linea = $key + 2; // Fila real en Excel (fila 1 son cabeceras)
            $cedula = trim((string) ($row['cedula_empleado'] ?? ''));

            // Validación de CECOs y porcentajes
            if ($this->canEditCecos) {
                $hasCeco = $this->hasValue($row, 'cod_ceco');
                $hasPorc = $this->hasValue($row, 'porcentajes');

                if ($hasCeco && $hasPorc) {
                    $cods = array_map('trim', explode('|', (string) $row['cod_ceco']));
                    $porcentajes = array_map('trim', explode('|', (string) $row['porcentajes']));

                    if (count($cods) === count($porcentajes)) {
                        foreach ($cods as $codigosCecos) {
                            if ($codigosCecos === '' || (!isset($this->skillsByCeco[$codigosCecos]) && !isset(self::ESPECIAL_CECO_SKILL_IDS[$codigosCecos]))) {
                                $validateAdd[] = "Linea {$linea}: El codigo del CECO {$codigosCecos} no existe.";
                            }
                        }
                    } else {
                        $validateAdd[] = "Linea {$linea}: Cantidad de CECOS debe ser igual a la cantidad de Porcentajes.";
                    }
                } elseif ($hasCeco xor $hasPorc) {
                    $validateAdd[] = "Linea {$linea}: Debe indicar tanto cod_ceco como porcentajes.";
                }
            }

            // Validación de cuenta bancaria única
            if ($this->hasValue($row, 'cuenta_bancaria')) {
                $cuenta = trim((string) $row['cuenta_bancaria']);
                if (isset($cuentasExistentes[$cuenta])) {
                    foreach ($cuentasExistentes[$cuenta] as $cedulaDuena) {
                        if ($cedulaDuena !== $cedula) {
                            $validateAdd[] = "Linea {$linea}: La cuenta Bancaria ingresada ya se encuentra registrada en otro expediente.";
                            break;
                        }
                    }
                }
                if (isset($cuentasEnArchivo[$cuenta]) && $cuentasEnArchivo[$cuenta] !== $cedula) {
                    $validateAdd[] = "Linea {$linea}: La cuenta Bancaria se encuentra duplicada dentro del mismo archivo.";
                } else {
                    $cuentasEnArchivo[$cuenta] = $cedula;
                }
            }

            // Validación de jerarquía Gerencia -> Cartera -> Skill
            $areaId = null;
            $carteraId = null;

            if ($this->hasValue($row, 'area_trabajo')) {
                $areaId = $this->areasByName[$this->normalize($row['area_trabajo'])] ?? null;
                if ($areaId === null) {
                    $validateAdd[] = "Linea {$linea}: La Gerencia ingresada no existe.";
                }
            }

            if ($this->hasValue($row, 'cartera')) {
                if ($areaId === null) {
                    $validateAdd[] = "Linea {$linea}: Ingrese la gerencia para poder asignar la cartera.";
                } else {
                    $carteraNorm = $this->normalize($row['cartera']);
                    $carteraId = $this->carterasByAreaAndName[$areaId][$carteraNorm] ?? null;
                    if ($carteraId === null) {
                        $validateAdd[] = "Linea {$linea}: La Unidad o Campaña '{$row['cartera']}' no pertenece a la Gerencia indicada.";
                    }
                }
            }

            if ($this->hasValue($row, 'skill')) {
                if ($carteraId === null) {
                    $validateAdd[] = "Linea {$linea}: Ingrese la cartera para poder asignar el skill.";
                } else {
                    $skillNorm = $this->normalize($row['skill']);
                    $skillId = $this->skillsByCarteraAndName[$carteraId][$skillNorm] ?? null;
                    if ($skillId === null) {
                        $validateAdd[] = "Linea {$linea}: El Segmento o Skill '{$row['skill']}' no pertenece a la Cartera indicada.";
                    } elseif (in_array($this->nivelPermisos, [2, 3, 4], true) && !in_array($skillId, $this->authorizedSkills, true)) {
                        $validateAdd[] = "Linea {$linea}: Usted no tiene asignado el skill/segmento para actualizar el registro.";
                    }
                }
            }

            // Validación de transporte cuando utiliza_transporte = SI
            if ($this->hasValue($row, 'utiliza_transporte') && strtoupper(trim((string) $row['utiliza_transporte'])) === 'SI') {
                if (!$this->hasValue($row, 'horario_transporte') || !isset($this->horarioTransporteMap[$this->normalize($row['horario_transporte'])])) {
                    $validateAdd[] = "Linea {$linea}: Debe indicar un horario de transporte valido (AM, PM o AMBOS).";
                }
                if (!$this->hasValue($row, 'zona_transporte') || !isset($this->zonasTransporte[$this->normalize($row['zona_transporte'])])) {
                    $validateAdd[] = "Linea {$linea}: Debe indicar una zona de transporte valida.";
                }
            }
        }

        if (!empty($validateAdd)) {
            throw new ValidateAditionals($validateAdd);
        }

        // Cargar todos los registros de personal a actualizar en UNA sola consulta
        $cedulasUnicas = array_values(array_unique($cedulasEmpleado));
        $personalesPorCedula = PersonalModel::whereIn('cedula_empleado', $cedulasUnicas)
            ->get()
            ->keyBy(function ($item) {
                return trim((string) $item->cedula_empleado);
            });

        // Cargar IDs de gerentes/jefes en una sola consulta si no estaban ya en caché
        $lideresPorCedula = [];
        $lideresFaltantes = [];
        foreach (array_unique($cedulasLideres) as $cedLider) {
            if (isset($this->personalValidationCache[$cedLider]) && $this->personalValidationCache[$cedLider]) {
                $lideresPorCedula[$cedLider] = (int) $this->personalValidationCache[$cedLider]->id;
            } else {
                $lideresFaltantes[] = $cedLider;
            }
        }
        if (!empty($lideresFaltantes)) {
            $extraLideres = PersonalModel::select('id', 'cedula_empleado')
                ->whereIn('cedula_empleado', $lideresFaltantes)
                ->get();
            foreach ($extraLideres as $lider) {
                $lideresPorCedula[trim((string) $lider->cedula_empleado)] = (int) $lider->id;
            }
        }

        $username = $this->authUser ? $this->authUser->username : (Auth::user()->username ?? 'system');
        $apiCedulasToDisable = [];
        $currentRow = 2;
        $currentCedula = '';

        DB::beginTransaction();

        try {
            $now = Carbon::now();

            foreach ($rows as $key => $row) {
                $currentRow = $key + 2;
                $currentCedula = trim((string) ($row['cedula_empleado'] ?? ''));

                /** @var PersonalModel|null $objPersonal */
                $objPersonal = $personalesPorCedula->get($currentCedula);
                if (!$objPersonal) {
                    throw new \RuntimeException("No se encontro el expediente con cedula {$currentCedula}.");
                }

                $mensajeLog = "Actualizacion Masiva de Expediente {$currentCedula}";

                // Guardar snapshot original antes de aplicar modificaciones
                $historial = $this->buildHistorialSnapshot($objPersonal, $username);

                // Reset explícito por fila para evitar fuga de valores entre iteraciones
                $area = null;
                $cartera = null;

                if ($this->hasValue($row, 'cod_profit')) {
                    $objPersonal->cod_profit = trim((string) $row['cod_profit']);
                }
                if ($this->hasValue($row, 'nacionalidad')) {
                    $objPersonal->nacionalidad = strtoupper(trim((string) $row['nacionalidad']));
                }
                if ($this->hasValue($row, 'primer_nombre')) {
                    $objPersonal->primer_nombre = ucfirst(strtolower(trim((string) $row['primer_nombre'])));
                }
                if ($this->hasValue($row, 'segundo_nombre')) {
                    $objPersonal->segundo_nombre = ucfirst(strtolower(trim((string) $row['segundo_nombre'])));
                }
                if ($this->hasValue($row, 'primer_apellido')) {
                    $objPersonal->primer_apellido = ucfirst(strtolower(trim((string) $row['primer_apellido'])));
                }
                if ($this->hasValue($row, 'especialidad')) {
                    $objPersonal->especialidad = ucfirst(strtolower(trim((string) $row['especialidad'])));
                }
                if ($this->hasValue($row, 'segundo_apellido')) {
                    $objPersonal->segundo_apellido = ucfirst(strtolower(trim((string) $row['segundo_apellido'])));
                }
                if ($this->hasValue($row, 'rif')) {
                    $objPersonal->rif = ucfirst(trim((string) $row['rif']));
                }
                if ($this->hasValue($row, 'email')) {
                    $objPersonal->email = trim((string) $row['email']);
                }

                if ($this->hasValue($row, 'nivel_academico')) {
                    $nivelId = $this->nivelAcademicoMap[$this->normalize($row['nivel_academico'])] ?? null;
                    if ($nivelId !== null) {
                        $objPersonal->nivel_academico = $nivelId;
                    }
                }
                if ($this->hasValue($row, 'fecha_nacimiento')) {
                    $fechaNac = $this->parseExcelDate($row['fecha_nacimiento']);
                    if ($fechaNac === null) {
                        throw new \RuntimeException('Formato invalido en fecha_nacimiento.');
                    }
                    $objPersonal->fecha_nacimiento = $fechaNac;
                }

                if ($this->hasValue($row, 'sexo')) {
                    $objPersonal->sexo = strtoupper(trim((string) $row['sexo']));
                }
                if ($this->hasValue($row, 'telefono_casa')) {
                    $objPersonal->telefono_casa = trim((string) $row['telefono_casa']);
                }
                if ($this->hasValue($row, 'telefono_movil')) {
                    $objPersonal->telefono_movil = trim((string) $row['telefono_movil']);
                }
                if ($this->hasValue($row, 'hijos')) {
                    $objPersonal->hijos = trim((string) $row['hijos']);
                }
                if ($this->hasValue($row, 'sector')) {
                    $objPersonal->sector = trim((string) $row['sector']);
                }
                if ($this->hasValue($row, 'direccion')) {
                    $objPersonal->direccion = trim((string) $row['direccion']);
                }

                if ($this->hasValue($row, 'utiliza_transporte')) {
                    if (strtoupper(trim((string) $row['utiliza_transporte'])) === 'SI') {
                        $objPersonal->activetransporte = 1;
                        $objPersonal->htransporte = $this->horarioTransporteMap[$this->normalize($row['horario_transporte'])];
                        $objPersonal->zona_transporte_id = $this->zonasTransporte[$this->normalize($row['zona_transporte'])];
                    } else {
                        $objPersonal->activetransporte = 0;
                        $objPersonal->htransporte = null;
                        $objPersonal->zona_transporte_id = 56;
                    }
                }

                if ($this->hasValue($row, 'fecha_ingreso')) {
                    $fechaIngreso = $this->parseExcelDate($row['fecha_ingreso']);
                    if ($fechaIngreso === null) {
                        throw new \RuntimeException('Formato invalido en fecha_ingreso.');
                    }
                    $objPersonal->fecha_ingreso = $fechaIngreso;
                }
                if ($this->hasValue($row, 'nomina')) {
                    $objPersonal->nomina_id = $this->nominas[$this->normalize($row['nomina'])];
                }
                if ($this->hasValue($row, 'estatus_cargo')) {
                    $estatusCargoId = $this->estatusCargoMap[$this->normalize($row['estatus_cargo'])] ?? null;
                    if ($estatusCargoId !== null) {
                        $objPersonal->estatuscargo = $estatusCargoId;
                    }
                }
                if ($this->hasValue($row, 'cargo')) {
                    $cargoId = $this->findCatalogId($this->cargos, $row['cargo']);
                    if ($cargoId === null) {
                        throw new \RuntimeException("El Cargo '{$row['cargo']}' no existe.");
                    }
                    $objPersonal->cargo_id = $cargoId;
                }
                if ($this->hasValue($row, 'horario_operativo')) {
                    $horarioOpId = $this->horarioOperativoMap[$this->normalize($row['horario_operativo'])] ?? null;
                    if ($horarioOpId !== null) {
                        $objPersonal->horario_operativo = $horarioOpId;
                    }
                }
                if ($this->hasValue($row, 'jornada')) {
                    $jornadaId = $this->jornadaMap[$this->normalize($row['jornada'])] ?? null;
                    if ($jornadaId !== null) {
                        $objPersonal->jornada = $jornadaId;
                    }
                }
                if ($this->hasValue($row, 'turno')) {
                    $objPersonal->turno = strtoupper(trim((string) $row['turno']));
                }
                if ($this->hasValue($row, 'nacionalidad_cuenta')) {
                    $objPersonal->nacionalidad_cuenta = ucfirst(strtolower(trim((string) $row['nacionalidad_cuenta'])));
                }
                if ($this->hasValue($row, 'cedula_titular')) {
                    $objPersonal->cedula_titular = trim((string) $row['cedula_titular']);
                }
                if ($this->hasValue($row, 'nombre_titular')) {
                    $objPersonal->nombre_titular = ucfirst(strtolower(trim((string) $row['nombre_titular'])));
                }
                if ($this->hasValue($row, 'banco')) {
                    $objPersonal->bancos_id = $this->bancos[$this->normalize($row['banco'])];
                }
                if ($this->hasValue($row, 'cuenta_bancaria')) {
                    $objPersonal->cuenta_bancaria = trim((string) $row['cuenta_bancaria']);
                }
                if ($this->hasValue($row, 'libranza')) {
                    $objPersonal->libranza_id = $this->libranzas[$this->normalize($row['libranza'])];
                }
                if ($this->hasValue($row, 'horario_entrada')) {
                    $horaEntrada = $this->parseExcelTime($row['horario_entrada']);
                    if ($horaEntrada === null) {
                        throw new \RuntimeException('Formato invalido en horario_entrada.');
                    }
                    $objPersonal->horario_entrada = $horaEntrada;
                }
                if ($this->hasValue($row, 'horario_salida')) {
                    $horaSalida = $this->parseExcelTime($row['horario_salida']);
                    if ($horaSalida === null) {
                        throw new \RuntimeException('Formato invalido en horario_salida.');
                    }
                    $objPersonal->horario_salida = $horaSalida;
                }
                if ($this->hasValue($row, 'gerente_area')) {
                    $objPersonal->gerente_area_id = $lideresPorCedula[trim((string) $row['gerente_area'])];
                }
                if ($this->hasValue($row, 'jefe_inmediato')) {
                    $objPersonal->jefe_inmediato = $lideresPorCedula[trim((string) $row['jefe_inmediato'])];
                }
                if ($this->hasValue($row, 'jefe_inmediato_segundo')) {
                    $objPersonal->jefe_inmediato_segundo = $lideresPorCedula[trim((string) $row['jefe_inmediato_segundo'])];
                }

                if ($this->hasValue($row, 'area_trabajo')) {
                    $area = $this->areasByName[$this->normalize($row['area_trabajo'])];
                    $objPersonal->area_trabajo_id = $area;
                }
                if ($this->hasValue($row, 'cartera')) {
                    $cartera = $this->carterasByAreaAndName[$area][$this->normalize($row['cartera'])];
                    $objPersonal->cartera_id = $cartera;
                }
                if ($this->hasValue($row, 'skill')) {
                    $skill = $this->skillsByCarteraAndName[$cartera][$this->normalize($row['skill'])];
                    $objPersonal->skill_id = $skill;
                }

                if ($this->hasValue($row, 'alimentacion')) {
                    $objPersonal->todoticket_alimentacion = in_array($this->normalize($row['alimentacion']), ['si', 'sí'], true) ? 1 : 0;
                }
                if ($this->hasValue($row, 'usuario_crm_portabilidad')) {
                    $objPersonal->usuario_crm_portabilidad = ucwords(strtolower(trim((string) $row['usuario_crm_portabilidad'])));
                }
                if ($this->hasValue($row, 'integral')) {
                    $objPersonal->todoticket_integral = in_array($this->normalize($row['integral']), ['si', 'sí'], true) ? 1 : 0;
                }

                // Contactos de emergencia y parentescos
                for ($i = 1; $i <= 3; $i++) {
                    $colContacto = "contacto_emergencia_{$i}";
                    $colParentesco = "parentesco_{$i}";
                    $colTelefono = "telefono_contacto_{$i}";

                    if ($this->hasValue($row, $colContacto)) {
                        $objPersonal->{"contacto{$i}_personal"} = ucwords(strtolower(trim((string) $row[$colContacto])));
                    }
                    if ($this->hasValue($row, $colParentesco)) {
                        $parentescoId = $this->parentescosByName[$this->normalize($row[$colParentesco])] ?? null;
                        if ($parentescoId === null) {
                            throw new \RuntimeException("El parentesco '{$row[$colParentesco]}' no existe.");
                        }
                        $objPersonal->{"contacto{$i}_parentesco"} = $parentescoId;
                    }
                    if ($this->hasValue($row, $colTelefono)) {
                        $objPersonal->{"contacto{$i}_telefono"} = ucwords(strtolower(trim((string) $row[$colTelefono])));
                    }
                }

                // Patologías
                $patologiasJson = json_decode($objPersonal->patologias ?? '[]', true);
                $patologiasJson = is_array($patologiasJson) ? $patologiasJson : [];
                $actualizoPatologias = false;

                foreach ($this->patologiaColumns as $patCol) {
                    if (!$this->hasValue($row, $patCol['colKey'])) {
                        continue;
                    }

                    $valor = $this->normalize($row[$patCol['colKey']]);
                    $actualizoPatologias = true;

                    if (in_array($valor, ['si', 'sí'], true)) {
                        $observacion = isset($row[$patCol['obsKey']]) ? trim((string) $row[$patCol['obsKey']]) : '';
                        $patologiasJson[$patCol['id']] = [
                            'value'       => 'on',
                            'medicamento' => $observacion !== '' ? $observacion : null,
                        ];
                    } elseif ($valor === 'no') {
                        unset($patologiasJson[$patCol['id']]);
                    }
                }

                if ($actualizoPatologias) {
                    $objPersonal->patologias = json_encode($patologiasJson, JSON_UNESCAPED_UNICODE);
                }

                // Contratos
                if ($this->hasValue($row, 'contrato1')) {
                    $valContrato1 = $this->parseExcelDate($row['contrato1']);
                    if ($valContrato1 === null) {
                        throw new \RuntimeException('Formato invalido en contrato1.');
                    }
                    $objPersonal->contrato_1 = $valContrato1;
                    $objPersonal->finalizacion_1 = Carbon::parse($valContrato1)
                        ->startOfDay()
                        ->addDays($this->diasContrato1 - 1)
                        ->format('Y-m-d');
                }
                if ($this->hasValue($row, 'contrato2')) {
                    $valContrato2 = $this->parseExcelDate($row['contrato2']);
                    if ($valContrato2 === null) {
                        throw new \RuntimeException('Formato invalido en contrato2.');
                    }
                    $objPersonal->contrato_2 = $valContrato2;
                    $objPersonal->finalizacion_2 = Carbon::parse($valContrato2)
                        ->startOfDay()
                        ->addDays((int) $row['tiempocontrato2'] - 1)
                        ->format('Y-m-d');
                }

                if ($this->hasValue($row, 'situacion_contractual')) {
                    $sitId = $this->contractualMap[$this->normalize($row['situacion_contractual'])] ?? null;
                    if ($sitId !== null) {
                        $objPersonal->situacion_contractual = $sitId;
                    }
                }
                if ($this->hasValue($row, 'estatus_carnet')) {
                    $carnetId = $this->estatusCarnetMap[$this->normalize($row['estatus_carnet'])] ?? null;
                    if ($carnetId !== null) {
                        $objPersonal->status_carnet = $carnetId;
                    }
                }

                if ($this->hasValue($row, 'sede_laboral')) {
                    $sedeNorm = $this->normalize($row['sede_laboral']);
                    if (!isset($this->sedes[$sedeNorm])) {
                        throw new \RuntimeException("La sede laboral '{$row['sede_laboral']}' no es valida.");
                    }
                    $objPersonal->sede_laboral = $this->sedes[$sedeNorm];
                }
                if ($this->hasValue($row, 'estado')) {
                    $objPersonal->estado_id = in_array($objPersonal->sede_laboral, ['STV', 'ATENAS'], true)
                        ? ($this->findCatalogId($this->estados, $row['estado'], true) ?? 3)
                        : 3;
                }
                if ($this->hasValue($row, 'ciudad')) {
                    $objPersonal->ciudad_id = in_array($objPersonal->sede_laboral, ['STV', 'ATENAS'], true)
                        ? ($this->findCatalogId($this->ciudades, $row['ciudad'], true) ?? 149)
                        : 149;
                }

                if ($this->hasValue($row, 'estatus') && $this->hasValue($row, 'fecha_egreso') && $this->hasValue($row, 'motivo_egreso')) {
                    $estatusId = $this->findCatalogId($this->estatusList, $row['estatus'], true);
                    if ($estatusId === null) {
                        throw new \RuntimeException("El estatus '{$row['estatus']}' no es valido.");
                    }
                    $fechaEgreso = $this->parseExcelDate($row['fecha_egreso']);
                    if ($fechaEgreso === null) {
                        throw new \RuntimeException('Formato invalido en fecha_egreso.');
                    }
                    $objPersonal->estatus_id = $estatusId;
                    $objPersonal->fecha_egreso = $fechaEgreso;
                    $objPersonal->motivo_egreso = ucwords(strtolower(trim((string) $row['motivo_egreso'])));

                    if (env('ACTIVE_API_AUTOSERVICIOS', false)) {
                        $apiCedulasToDisable[] = $objPersonal->cedula_empleado;
                    }
                }

                // Centros de costo asignados
                $this->syncCentrosCosto($objPersonal, $row, $now);

                if ($objPersonal->fecha_egreso !== null && (int) $objPersonal->estatus_id === 1) {
                    $objPersonal->fecha_egreso = null;
                    $objPersonal->motivo_egreso = null;
                }

                // Registrar campos modificados y guardar historial UNA sola vez
                $changedFields = $objPersonal->getDirty();
                $historial->campos_alt = json_encode(array_keys($changedFields));
                $historial->valores_nuevos = json_encode($changedFields);
                $historial->save();

                $objPersonal->save();

                $this->activity($mensajeLog, json_encode([$objPersonal, $row]));
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Error en UpdatePersonalImport', [
                'fila'    => $currentRow,
                'cedula'  => $currentCedula,
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            $prefijo = $currentCedula !== ''
                ? "Fila {$currentRow} (Cedula {$currentCedula}): "
                : "Fila {$currentRow}: ";

            throw new ValidateAditionals([$prefijo . $e->getMessage() . ' (Linea ' . $e->getLine() . ')']);
        }

        // Ejecutar notificaciones externas solo después de confirmar la transacción
        foreach ($apiCedulasToDisable as $cedulaEgresada) {
            try {
                $api = new ApiCheckautoservicios('URL_DISBLED_AUTOSERVICIOS', $cedulaEgresada);
                $api->CheckInfinityPersonal();
            } catch (\Throwable $apiError) {
                Log::warning('Fallo ApiCheckautoservicios tras UpdatePersonalImport', [
                    'cedula'  => $cedulaEgresada,
                    'message' => $apiError->getMessage(),
                ]);
            }
        }

        \Session::flash('success', "Un total de {$cantidad} Expedientes fueron actualizados exitosamente, por favor valide los datos.");
        return true;
    }

    private function buildHistorialSnapshot(PersonalModel $objPersonal, string $username): HistoricoPersonalModel
    {
        $historial = new HistoricoPersonalModel();

        $historial->cod_profit = $objPersonal->cod_profit;
        $historial->image = $objPersonal->image;
        $historial->nacionalidad = $objPersonal->nacionalidad;
        $historial->cedula_empleado = $objPersonal->cedula_empleado;
        $historial->primer_nombre = $objPersonal->primer_nombre;
        $historial->segundo_nombre = $objPersonal->segundo_nombre;
        $historial->primer_apellido = $objPersonal->primer_apellido;
        $historial->segundo_apellido = $objPersonal->segundo_apellido;
        $historial->email = $objPersonal->email;
        $historial->nivel_academico = $objPersonal->getRawOriginal('nivel_academico');
        $historial->especialidad = $objPersonal->especialidad;
        $historial->rif = $objPersonal->rif;
        $historial->fecha_nacimiento = $objPersonal->fecha_nacimiento;

        $historial->sexo = $objPersonal->sexo;
        $historial->telefono_casa = $objPersonal->telefono_casa;
        $historial->telefono_movil = $objPersonal->telefono_movil;
        $historial->hijos = $objPersonal->hijos;
        $historial->sector = $objPersonal->sector;

        $historial->estado_id = $objPersonal->estado_id;
        $historial->ciudad_id = $objPersonal->ciudad_id;

        $historial->activetransporte = $objPersonal->activetransporte;
        $historial->htransporte = $objPersonal->htransporte;
        $historial->zona_transporte_id = $objPersonal->zona_transporte_id;

        $historial->direccion = $objPersonal->direccion;
        $historial->fecha_ingreso = $objPersonal->fecha_ingreso;
        $historial->nomina_id = $objPersonal->nomina_id;
        $historial->cargo_id = $objPersonal->cargo_id;
        $historial->estatuscargo = $objPersonal->getRawOriginal('estatuscargo');

        $historial->nacionalidad_cuenta = $objPersonal->nacionalidad_cuenta;
        $historial->cedula_titular = $objPersonal->cedula_titular;
        $historial->nombre_titular = ucfirst(strtolower((string) $objPersonal->nombre_titular));
        $historial->bancos_id = $objPersonal->bancos_id;
        $historial->cuenta_bancaria = $objPersonal->cuenta_bancaria;

        $historial->todoticket_integral = $objPersonal->todoticket_integral;
        $historial->todoticket_alimentacion = $objPersonal->todoticket_alimentacion;

        $historial->sede_laboral = $objPersonal->sede_laboral;
        $historial->horario_operativo = $objPersonal->getRawOriginal('horario_operativo');
        $historial->jornada = $objPersonal->getRawOriginal('jornada');

        $historial->turno = $objPersonal->turno;

        $historial->libranza_id = $objPersonal->libranza_id;
        $historial->horario_entrada = $objPersonal->horario_entrada;
        $historial->horario_salida = $objPersonal->horario_salida;

        $historial->gerente_area_id = $objPersonal->gerente_area_id;
        $historial->jefe_inmediato = $objPersonal->jefe_inmediato;
        $historial->jefe_inmediato_segundo = $objPersonal->jefe_inmediato_segundo;

        $historial->area_trabajo_id = $objPersonal->area_trabajo_id;
        $historial->cartera_id = $objPersonal->cartera_id;
        $historial->skill_id = $objPersonal->skill_id;

        $historial->contrato_1 = $objPersonal->contrato_1;
        $historial->finalizacion_1 = $objPersonal->finalizacion_1;
        $historial->contrato_2 = $objPersonal->contrato_2;
        $historial->finalizacion_2 = $objPersonal->finalizacion_2;

        $historial->situacion_contractual = $objPersonal->getRawOriginal('situacion_contractual');
        $historial->status_carnet = $objPersonal->getRawOriginal('status_carnet');
        $historial->observaciones_egreso = $objPersonal->observaciones_egreso;
        $historial->fecha_egreso = $objPersonal->fecha_egreso;
        $historial->motivo_egreso = $objPersonal->getRawOriginal('motivo_egreso');
        $historial->estatus_id = $objPersonal->estatus_id;

        $historial->contacto1_personal = $objPersonal->contacto1_personal;
        $historial->contacto1_parentesco = $objPersonal->contacto1_parentesco;
        $historial->contacto1_telefono = $objPersonal->contacto1_telefono;

        $historial->contacto2_personal = $objPersonal->contacto2_personal;
        $historial->contacto2_parentesco = $objPersonal->contacto2_parentesco;
        $historial->contacto2_telefono = $objPersonal->contacto2_telefono;

        $historial->contacto3_personal = $objPersonal->contacto3_personal;
        $historial->contacto3_parentesco = $objPersonal->contacto3_parentesco;
        $historial->contacto3_telefono = $objPersonal->contacto3_telefono;

        $historial->patologias = $objPersonal->patologias;

        $historial->vacaciones_init = $objPersonal->vacaciones_init;
        $historial->vacaciones_end = $objPersonal->vacaciones_end;
        $historial->usuario_crm_portabilidad = $objPersonal->usuario_crm_portabilidad;
        $historial->user_id = $objPersonal->user_id;

        $historial->modificado_por = $username;
        $historial->personal_id = $objPersonal->id;

        return $historial;
    }

    private function syncCentrosCosto(PersonalModel $objPersonal, $row, Carbon $now): void
    {
        if ($this->canEditCecos && $this->hasValue($row, 'cod_ceco') && $this->hasValue($row, 'porcentajes')) {
            $cods = array_map('trim', explode('|', (string) $row['cod_ceco']));
            $porcentajes = array_map('trim', explode('|', (string) $row['porcentajes']));

            CentroCostoAsignadoModel::where('personal_id', $objPersonal->id)->delete();

            $insertRows = [];
            foreach ($cods as $llave => $codigosCecos) {
                if (isset(self::ESPECIAL_CECO_SKILL_IDS[$codigosCecos])) {
                    $aplicar = self::ESPECIAL_CECO_SKILL_IDS[$codigosCecos];
                    $cecoCartera = $objPersonal->cartera_id;
                } else {
                    $cecoSkill = $this->skillsByCeco[$codigosCecos];
                    $aplicar = $cecoSkill['id'];
                    $cecoCartera = $cecoSkill['cartera_id'];
                }

                $insertRows[] = [
                    'skill_id'    => $aplicar,
                    'cartera_id'  => $cecoCartera,
                    'personal_id' => $objPersonal->id,
                    'porcentaje'  => $porcentajes[$llave],
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ];
            }

            if (!empty($insertRows)) {
                CentroCostoAsignadoModel::insert($insertRows);
            }
            return;
        }

        $verifiSkill = $this->skillsById[(int) $objPersonal->skill_id] ?? null;
        if ($verifiSkill !== null && ($verifiSkill['cod_ceco'] != '00000' || $verifiSkill['cod_ceco'] === null)) {
            CentroCostoAsignadoModel::where('personal_id', $objPersonal->id)->delete();
            CentroCostoAsignadoModel::insert([
                'personal_id' => $objPersonal->id,
                'cartera_id'  => $objPersonal->cartera_id,
                'skill_id'    => $objPersonal->skill_id,
                'porcentaje'  => null,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'nacionalidad' => function ($attribute, $value, $onFailure) {
                $v = strtoupper(trim((string) $value));
                if ($v !== '' && !in_array($v, ['V', 'E', 'P'], true)) {
                    $onFailure('La nacionalidad ingresada no existe.');
                }
            },
            'nacionalidad_cuenta' => function ($attribute, $value, $onFailure) {
                $v = strtoupper(trim((string) $value));
                if ($v !== '' && !in_array($v, ['V', 'E', 'P'], true)) {
                    $onFailure('La nacionalidad del Titular de Cuenta no existe.');
                }
            },
            'cedula_empleado' => function ($attribute, $value, $onFailure) {
                $cedula = trim((string) $value);
                if ($cedula === '') {
                    $onFailure('La cedula del empleado es obligatoria.');
                    return;
                }

                if (isset($this->blacklistCedulas[$cedula])) {
                    $onFailure('Esta Persona se encuentra en Lista Negra. No se puede actualizar.');
                } elseif (!ctype_digit($cedula)) {
                    $onFailure('La Cedula de Identidad debe ser solo numerica.');
                    return;
                }

                $objPersonal = $this->getPersonalForValidation($cedula);
                if (!$objPersonal) {
                    $onFailure('La cedula no existe en el listado de personal.');
                    return;
                }

                $situacion = $objPersonal->getRawOriginal('situacion_contractual');
                if ((int) $situacion !== 3 && $objPersonal->fecha_egreso !== null && !$this->canBypassBlock) {
                    $diferenciaEnDias = Carbon::today()->diffInDays(Carbon::parse($objPersonal->fecha_egreso));
                    if ($diferenciaEnDias <= $this->diasParaRecontratar) {
                        $onFailure('Esta persona tiene menos de ' . $this->diasParaRecontratar . ' Dias de Egresado.');
                    }
                }
            },
            'nivel_academico' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->nivelAcademicoMap[$v])) {
                    $onFailure('El nivel academico del empleado es invalido.');
                }
            },
            'fecha_nacimiento' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->parseExcelDate($value) === null) {
                    $onFailure('El formato de la fecha de nacimiento no es correcto.');
                }
            },
            'fecha_ingreso' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->parseExcelDate($value) === null) {
                    $onFailure('El formato de la fecha de ingreso no es correcto.');
                }
            },
            'sexo' => function ($attribute, $value, $onFailure) {
                $v = strtoupper(trim((string) $value));
                if ($v !== '' && !in_array($v, ['M', 'F'], true)) {
                    $onFailure('El sexo del empleado es invalido.');
                }
            },
            'zona_transporte' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->zonasTransporte[$v])) {
                    $onFailure('La zona de transporte ingresada no existe.');
                }
            },
            'nomina' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->nominas[$v])) {
                    $onFailure('La nomina ingresada no existe.');
                }
            },
            'estatus_cargo' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->estatusCargoMap[$v])) {
                    $onFailure('El estatus del cargo ingresado es invalido.');
                }
            },
            'cargo' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->cargos[$v])) {
                    $onFailure('El Cargo ingresado no existe.');
                }
            },
            'banco' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->bancos[$v])) {
                    $onFailure('El nombre del banco no existe.');
                }
            },
            'cuenta_bancaria' => function ($attribute, $value, $onFailure) {
                $v = trim((string) $value);
                if ($v !== '' && strlen($v) < 20) {
                    $onFailure('La cuenta Bancaria debe tener una longitud de 20 Digitos.');
                }
            },
            'horario_operativo' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->horarioOperativoMap[$v])) {
                    $onFailure('El horario operativo del empleado es invalido.');
                }
            },
            'jornada' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->jornadaMap[$v])) {
                    $onFailure('La jornada del empleado debe ser 8 Horas o 6 Horas.');
                }
            },
            'turno' => function ($attribute, $value, $onFailure) {
                $v = strtoupper(trim((string) $value));
                if ($v !== '' && !in_array($v, ['AM', 'PM'], true)) {
                    $onFailure('El turno del empleado debe ser AM o PM.');
                }
            },
            'libranza' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->libranzas[$v])) {
                    $onFailure('La libranza ingresada no existe.');
                }
            },
            'horario_entrada' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->parseExcelTime($value) === null) {
                    $onFailure('El formato del horario de entrada no es correcto.');
                }
            },
            'horario_salida' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->parseExcelTime($value) === null) {
                    $onFailure('El formato del horario de salida no es correcto.');
                }
            },
            'gerente_area' => function ($attribute, $value, $onFailure) {
                $cedula = trim((string) $value);
                if ($cedula === '') {
                    return;
                }

                $gerente = $this->getPersonalForValidation($cedula);
                if (!$gerente) {
                    $onFailure('La cedula del gerente del area ingresado no existe.');
                    return;
                }

                if (!in_array((int) $gerente->cargo_id, self::GERENTE_CARGO_IDS, true)) {
                    $onFailure('El numero de cedula ingresado no corresponde al de un gerente de area.');
                }
            },
            'jefe_inmediato' => function ($attribute, $value, $onFailure) {
                $cedula = trim((string) $value);
                if ($cedula !== '' && !$this->getPersonalForValidation($cedula)) {
                    $onFailure('La cedula del jefe inmediato ingresado no existe.');
                }
            },
            'jefe_inmediato_segundo' => function ($attribute, $value, $onFailure) {
                $cedula = trim((string) $value);
                if ($cedula !== '' && !$this->getPersonalForValidation($cedula)) {
                    $onFailure('La cedula del jefe inmediato segundo ingresado no existe.');
                }
            },
            'area_trabajo' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v === '') {
                    return;
                }

                if (!isset($this->areasByName[$v])) {
                    $onFailure('La Gerencia ingresada no existe.');
                    return;
                }

                if (in_array($this->nivelPermisos, [2, 3, 4], true)) {
                    $areaActivaId = $this->areasActivasByName[$v] ?? null;
                    if ($areaActivaId === null || !in_array($areaActivaId, $this->authorizedAreas, true)) {
                        $onFailure('No cuenta con los permisos para acceder a esta Gerencia.');
                    }
                }
            },
            'cartera' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->carterasActivasSet[$v])) {
                    $onFailure('La Unidad o Campaña ingresada no existe.');
                }
            },
            'skill' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v === '') {
                    return;
                }

                $skillIds = $this->skillsActivosByName[$v] ?? [];
                if (empty($skillIds)) {
                    $onFailure('El Segmento o Skill ingresado no existe.');
                    return;
                }

                if (in_array($this->nivelPermisos, [2, 3, 4], true)) {
                    if (empty(array_intersect($skillIds, $this->authorizedSkills))) {
                        $onFailure('Usted no tiene asignado el skill/segmento para actualizar el registro.');
                    }
                }
            },
            'situacion_contractual' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->contractualMap[$v])) {
                    $onFailure('La situacion contractual ingresada es invalida.');
                }
            },
            'sede_laboral' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->sedes[$v])) {
                    $onFailure('La sede laboral es invalida.');
                }
            },
            'estado' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->findCatalogId($this->estados, $value, true) === null) {
                    $onFailure('El estado no existe.');
                }
            },
            'ciudad' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->findCatalogId($this->ciudades, $value, true) === null) {
                    $onFailure('La ciudad ingresada no existe.');
                }
            },
            'contrato1' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->parseExcelDate($value) === null) {
                    $onFailure('El formato del Contrato 1 no es correcto.');
                }
            },
            'fecha_egreso' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->parseExcelDate($value) === null) {
                    $onFailure('El formato de la fecha de egreso no es correcto.');
                }
            },
            'estatus' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->findCatalogId($this->estatusList, $value, true) === null) {
                    $onFailure('El estatus ingresado no es correcto.');
                }
            },
            'motivo_egreso' => function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->findCatalogId($this->motivosEgreso, $value, true) === null) {
                    $onFailure('El motivo de egreso no es correcto.');
                }
            },
            '*.contrato2' => ['nullable', function ($attribute, $value, $onFailure) {
                if (trim((string) $value) !== '' && $this->parseExcelDate($value) === null) {
                    $onFailure('El formato del Contrato 2 no es correcto.');
                }
            }],
            'tiempocontrato2' => ['nullable', 'required_with:*.contrato2', 'in:90,60,120,180,240,270'],
            'estatus_carnet' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->estatusCarnetMap[$v])) {
                    $onFailure('El estatus del carnet es invalido.');
                }
            },
            'parentesco_1' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->parentescosByName[$v])) {
                    $onFailure('El Parentesco 1 ingresado no es correcto.');
                }
            },
            'parentesco_2' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->parentescosByName[$v])) {
                    $onFailure('El Parentesco 2 ingresado no es correcto.');
                }
            },
            'parentesco_3' => function ($attribute, $value, $onFailure) {
                $v = $this->normalize($value);
                if ($v !== '' && !isset($this->parentescosByName[$v])) {
                    $onFailure('El Parentesco 3 ingresado no es correcto.');
                }
            },
        ];
    }
}
