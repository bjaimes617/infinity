<?php

namespace App\Exports\Personal;

use Generator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Symfony\Component\HttpFoundation\StreamedResponse;

abstract class BasePersonalExport implements FromGenerator, WithHeadings, WithCustomCsvSettings
{
    protected const CHUNK_SIZE = 1000;

    protected const SELECT_COLUMNS = [
        'dir_personal.id',
        'dir_personal.created_at',
        'dir_personal.nacionalidad',
        'dir_personal.cedula_empleado',
        'dir_personal.rif',
        'dir_personal.primer_nombre',
        'dir_personal.segundo_nombre',
        'dir_personal.primer_apellido',
        'dir_personal.segundo_apellido',
        'dir_personal.email',
        'dir_personal.nivel_academico',
        'dir_personal.especialidad',
        'dir_personal.fecha_nacimiento',
        'dir_personal.sexo',
        'dir_personal.telefono_casa',
        'dir_personal.telefono_movil',
        'dir_personal.hijos',
        'dir_personal.estado_id',
        'dir_personal.ciudad_id',
        'dir_personal.sector',
        'dir_personal.direccion',
        'dir_personal.activetransporte',
        'dir_personal.htransporte',
        'dir_personal.zona_transporte_id',
        'dir_personal.fecha_ingreso',
        'dir_personal.nomina_id',
        'dir_personal.cargo_id',
        'dir_personal.estatuscargo',
        'dir_personal.nacionalidad_cuenta',
        'dir_personal.cedula_titular',
        'dir_personal.nombre_titular',
        'dir_personal.bancos_id',
        'dir_personal.cuenta_bancaria',
        'dir_personal.todoticket_integral',
        'dir_personal.todoticket_alimentacion',
        'dir_personal.horario_operativo',
        'dir_personal.jornada',
        'dir_personal.turno',
        'dir_personal.libranza_id',
        'dir_personal.horario_entrada',
        'dir_personal.horario_salida',
        'dir_personal.sede_laboral',
        'dir_personal.gerente_area_id',
        'dir_personal.jefe_inmediato',
        'dir_personal.jefe_inmediato_segundo',
        'dir_personal.area_trabajo_id',
        'dir_personal.cartera_id',
        'dir_personal.skill_id',
        'dir_personal.estatus_id',
        'dir_personal.contrato_1',
        'dir_personal.finalizacion_1',
        'dir_personal.contrato_2',
        'dir_personal.finalizacion_2',
        'dir_personal.situacion_contractual',
        'dir_personal.fecha_egreso',
        'dir_personal.motivo_egreso',
        'dir_personal.image',
        'dir_personal.usuario_crm_portabilidad',
        'dir_personal.contacto1_personal',
        'dir_personal.contacto1_parentesco',
        'dir_personal.contacto1_telefono',
        'dir_personal.contacto2_personal',
        'dir_personal.contacto2_parentesco',
        'dir_personal.contacto2_telefono',
        'dir_personal.contacto3_personal',
        'dir_personal.contacto3_parentesco',
        'dir_personal.contacto3_telefono',
    ];

    private const NIVEL_ACADEMICO_MAP = [
        '1' => 'BACHILLER',
        '2' => 'T.S.U',
        '3' => 'LIC',
        '4' => 'ING.',
        '5' => 'OTRO',
        '6' => 'TECNICO MEDIO',
        '7' => 'MAGISTER',
        '8' => 'ESTUDIANTE',
    ];

    private const ESTATUS_CARGO_MAP = [
        '1' => 'Periodo de Prueba',
        '2' => 'Encargado',
        '3' => 'Titular',
    ];

    private const JORNADA_MAP = [
        '1' => '8 Horas',
        '2' => '6 Horas',
    ];

    private const SITUACION_CONTRACTUAL_MAP = [
        '1' => 'Contratado',
        '2' => 'Fijo',
        '3' => 'Freelance',
        '4' => 'Honorarios',
        '5' => 'Finalizado',
        '6' => 'Abandono',
        '7' => 'Pendiente por contrato',
        '8' => 'Ingreso No Efectivo',
        '9' => 'Pendiente por Documentacion',
    ];

    private const HTRANSPORTE_MAP = [
        '1' => 'AM',
        '2' => 'PM',
        '3' => 'Ambos',
    ];

    /** @var EloquentBuilder|QueryBuilder|Collection|LazyCollection|iterable */
    protected $personal;

    /** @var array<int|string, string> */
    protected array $horariosLaborales = [];

    /** @var array<int|string, string> */
    protected array $cargos = [];

    /** @var array<int|string, string> */
    protected array $estatus = [];

    /** @var array<int|string, string> */
    protected array $bancos = [];

    /** @var array<int|string, string> */
    protected array $areas = [];

    /** @var array<int|string, string> */
    protected array $libranzas = [];

    /** @var array<int|string, string> */
    protected array $carteras = [];

    /** @var array<int|string, object> */
    protected array $skills = [];

    /** @var array<int|string, string> */
    protected array $zonasTransporte = [];

    /** @var array<int|string, string> */
    protected array $nominas = [];

    /** @var array<int|string, object> */
    protected array $estados = [];

    /** @var array<int|string, string> */
    protected array $regiones = [];

    /** @var array<int|string, string> */
    protected array $ciudades = [];

    /** @var array<int|string, string> */
    protected array $parentescos = [];

    /** @var array<int|string, string|null> */
    protected array $leadersCache = [];

    public function __construct($personal)
    {
        $this->personal = $personal;
    }

    public function getCsvSettings(): array
    {
        return [
            'delimiter' => ';',
            'use_bom' => true,
        ];
    }

    /**
     * Stream the CSV directly to the HTTP response without building a PhpSpreadsheet
     * worksheet in memory (dramatically lowers memory usage and response time).
     */
    public function toCsvStreamResponse(string $filename): StreamedResponse
    {
        return response()->streamDownload(function () {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            $this->writeCsvToStream($handle);
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Stream the CSV directly to a Laravel filesystem disk.
     */
    public function storeCsv(string $path, ?string $disk = null): bool
    {
        $temp = tmpfile();
        if ($temp === false) {
            throw new \RuntimeException('No se pudo crear archivo temporal para la exportación CSV.');
        }

        try {
            $this->writeCsvToStream($temp);
            rewind($temp);

            return Storage::disk($disk)->put($path, $temp);
        } finally {
            fclose($temp);
        }
    }

    /**
     * @param  resource  $handle
     */
    public function writeCsvToStream($handle): void
    {
        fwrite($handle, "\xEF\xBB\xBF");
        $this->writeCsvRow($handle, $this->headings());

        foreach ($this->generator() as $row) {
            $this->writeCsvRow($handle, $row);
        }
    }

    /**
     * @param  resource  $handle
     */
    private function writeCsvRow($handle, array $row): void
    {
        $escaped = [];
        foreach ($row as $value) {
            $escaped[] = '"' . str_replace('"', '""', (string) ($value ?? '')) . '"';
        }

        fwrite($handle, implode(';', $escaped) . PHP_EOL);
    }

    public function generator(): Generator
    {
        $this->loadLookupMaps();

        foreach ($this->iterateChunks() as $chunk) {
            if (empty($chunk)) {
                continue;
            }

            $cecosByPersonal = $this->preloadChunkRelations($chunk);

            foreach ($chunk as $row) {
                $rowId = $row->id ?? null;
                yield $this->buildRow($row, $rowId !== null ? ($cecosByPersonal[$rowId] ?? null) : null);
            }
        }
    }

    /**
     * Build the final CSV row for a single personal record.
     *
     * @param  object  $row
     * @param  array{cod: string, nombre: string, porcentaje: string}|null  $cecos
     */
    abstract protected function buildRow(object $row, ?array $cecos): array;

    protected function buildBaseRow(
        object $row,
        string $createdAtFormat,
        ?string $emptyBancoFallback,
        ?string $emptySkillFallback
    ): array {
        $isModel = $row instanceof Model;
        $raw = $isModel ? $row->getAttributes() : (array) $row;

        $estadoId = $raw['estado_id'] ?? null;
        $estadoObj = $estadoId !== null ? ($this->estados[$estadoId] ?? null) : null;
        $estado = $estadoObj?->nombre_estado;
        $region = ($estadoObj !== null && $estadoObj->region_id !== null)
            ? ($this->regiones[$estadoObj->region_id] ?? null)
            : null;

        $ciudadId = $raw['ciudad_id'] ?? null;
        $ciudad = $ciudadId !== null ? ($this->ciudades[$ciudadId] ?? null) : null;

        $zonaId = $raw['zona_transporte_id'] ?? null;
        $zonaTransporte = ($zonaId !== null && isset($this->zonasTransporte[$zonaId]))
            ? $this->zonasTransporte[$zonaId]
            : 'N/A';

        $htransporteRaw = $raw['htransporte'] ?? null;
        if ($htransporteRaw === null) {
            $htransporte = '';
        } else {
            $htransporte = self::HTRANSPORTE_MAP[(string) $htransporteRaw] ?? $htransporteRaw;
        }

        $gerenteId = $raw['gerente_area_id'] ?? null;
        $gerente = ($gerenteId !== null && isset($this->leadersCache[$gerenteId]))
            ? $this->leadersCache[$gerenteId]
            : 'N/A';

        $primerLiderId = $raw['jefe_inmediato'] ?? null;
        $primerLider = ($primerLiderId !== null && isset($this->leadersCache[$primerLiderId]))
            ? $this->leadersCache[$primerLiderId]
            : 'N/A';

        $segundoLiderId = $raw['jefe_inmediato_segundo'] ?? null;
        $segundoLider = ($segundoLiderId !== null && isset($this->leadersCache[$segundoLiderId]))
            ? $this->leadersCache[$segundoLiderId]
            : 'N/A';

        $carteraId = $raw['cartera_id'] ?? null;
        $cartera = ($carteraId !== null && isset($this->carteras[$carteraId]))
            ? $this->carteras[$carteraId]
            : 'N/A';

        $skillId = $raw['skill_id'] ?? null;
        $skill = ($skillId !== null && isset($this->skills[$skillId]))
            ? $this->skills[$skillId]->nombre_skill
            : $emptySkillFallback;

        $bancoId = $raw['bancos_id'] ?? null;
        $banco = ($bancoId !== null && isset($this->bancos[$bancoId]))
            ? $this->bancos[$bancoId]
            : $emptyBancoFallback;

        $nominaId = $raw['nomina_id'] ?? null;
        $nomina = $nominaId !== null ? ($this->nominas[$nominaId] ?? null) : null;

        $cargoId = $raw['cargo_id'] ?? null;
        $cargo = $cargoId !== null ? ($this->cargos[$cargoId] ?? null) : null;

        $libranzaId = $raw['libranza_id'] ?? null;
        $libranza = $libranzaId !== null ? ($this->libranzas[$libranzaId] ?? null) : null;

        $areaId = $raw['area_trabajo_id'] ?? null;
        $gerencia = $areaId !== null ? ($this->areas[$areaId] ?? null) : null;

        $estatusId = $raw['estatus_id'] ?? null;
        $estatus = $estatusId !== null ? ($this->estatus[$estatusId] ?? null) : null;

        $contrato2Raw = $raw['contrato_2'] ?? null;
        if ($contrato2Raw === null || $contrato2Raw === '') {
            $contrato2 = null;
            $finalContrato2 = null;
        } else {
            $contrato2 = $this->formatDate($contrato2Raw, 'd/m/Y');
            $finalContrato2 = $this->formatDate($raw['finalizacion_2'] ?? null, 'd/m/Y');
        }

        $nivelAcademicoRaw = $raw['nivel_academico'] ?? null;
        $nivelAcademico = $nivelAcademicoRaw !== null
            ? (self::NIVEL_ACADEMICO_MAP[(string) $nivelAcademicoRaw] ?? '')
            : '';

        $estatusCargoRaw = $raw['estatuscargo'] ?? null;
        $estatusCargo = $estatusCargoRaw !== null
            ? (self::ESTATUS_CARGO_MAP[(string) $estatusCargoRaw] ?? '')
            : '';

        $horarioOperativoRaw = $raw['horario_operativo'] ?? null;
        $horarioOperativo = $horarioOperativoRaw !== null
            ? ($this->horariosLaborales[(string) $horarioOperativoRaw] ?? '')
            : '';

        $jornadaRaw = $raw['jornada'] ?? null;
        $jornada = $jornadaRaw !== null
            ? (self::JORNADA_MAP[(string) $jornadaRaw] ?? '')
            : '';

        $situacionRaw = $raw['situacion_contractual'] ?? null;
        $situacionContractual = $situacionRaw !== null
            ? (self::SITUACION_CONTRACTUAL_MAP[(string) $situacionRaw] ?? '')
            : '';

        return [
            $this->formatDate($raw['created_at'] ?? null, $createdAtFormat),
            $raw['nacionalidad'] ?? null,
            $raw['cedula_empleado'] ?? null,
            $raw['rif'] ?? null,
            $raw['primer_nombre'] ?? null,
            $raw['segundo_nombre'] ?? null,
            $raw['primer_apellido'] ?? null,
            $raw['segundo_apellido'] ?? null,
            $raw['email'] ?? null,
            $nivelAcademico,
            $raw['especialidad'] ?? null,
            $this->formatDate($raw['fecha_nacimiento'] ?? null, 'd/m/Y'),
            $raw['sexo'] ?? null,
            $raw['telefono_casa'] ?? null,
            $raw['telefono_movil'] ?? null,
            $raw['hijos'] ?? null,
            $region,
            $estado,
            $ciudad,
            $raw['sector'] ?? null,
            $raw['direccion'] ?? null,
            ($raw['activetransporte'] ?? null) == '1' ? 'SI' : 'NO',
            $htransporte,
            $zonaTransporte,
            $this->formatDate($raw['fecha_ingreso'] ?? null, 'd/m/Y'),
            $nomina,
            $cargo,
            $estatusCargo,
            $raw['nacionalidad_cuenta'] ?? null,
            $raw['cedula_titular'] ?? null,
            $raw['nombre_titular'] ?? null,
            $banco,
            "'" . (string) ($raw['cuenta_bancaria'] ?? ''),
            ($raw['todoticket_integral'] ?? null) == 1 ? 'SI' : 'NO',
            ($raw['todoticket_alimentacion'] ?? null) == 1 ? 'SI' : 'NO',
            $horarioOperativo,
            $jornada,
            $raw['turno'] ?? null,
            $libranza,
            $this->formatDate($raw['horario_entrada'] ?? null, 'h:i:s'),
            $this->formatDate($raw['horario_salida'] ?? null, 'h:i:s'),
            $raw['sede_laboral'] ?? null,
            $gerente,
            $primerLider,
            $segundoLider,
            $gerencia,
            $cartera,
            $skill,
            $estatus,
            $this->formatDate($raw['contrato_1'] ?? null, 'd/m/Y'),
            $this->formatDate($raw['finalizacion_1'] ?? null, 'd/m/Y'),
            $contrato2,
            $finalContrato2,
            $situacionContractual,
            $this->formatDate($raw['fecha_egreso'] ?? null, 'd/m/Y'),
            strtolower((string) ($raw['motivo_egreso'] ?? '')),
            ($raw['image'] ?? null) !== null ? 'SI' : 'NO',
        ];
    }

    /**
     * Build the emergency contact columns for a single personal record.
     *
     * @param  array<string, mixed>  $raw
     * @return array<int, mixed>
     */
    protected function buildContactColumns(array $raw): array
    {
        $parentesco1Id = $raw['contacto1_parentesco'] ?? null;
        $parentesco2Id = $raw['contacto2_parentesco'] ?? null;
        $parentesco3Id = $raw['contacto3_parentesco'] ?? null;

        return [
            $raw['contacto1_personal'] ?? null,
            $parentesco1Id !== null ? ($this->parentescos[$parentesco1Id] ?? null) : null,
            $raw['contacto1_telefono'] ?? null,
            $raw['contacto2_personal'] ?? null,
            $parentesco2Id !== null ? ($this->parentescos[$parentesco2Id] ?? null) : null,
            $raw['contacto2_telefono'] ?? null,
            $raw['contacto3_personal'] ?? null,
            $parentesco3Id !== null ? ($this->parentescos[$parentesco3Id] ?? null) : null,
            $raw['contacto3_telefono'] ?? null,
        ];
    }

    protected function formatDate($value, string $format): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $timestamp = strtotime((string) $value);

        return $timestamp !== false ? date($format, $timestamp) : null;
    }

    ///precarga consultas
    private function loadLookupMaps(): void
    {
        $this->horariosLaborales = config('app.horariolaboral', []);
        $this->cargos = DB::table('dir_cargo')->pluck('nombre_cargo', 'id')->all();
        $this->estatus = DB::table('dir_estatus')->pluck('estatus', 'id')->all();
        $this->bancos = DB::table('dir_bancos')->pluck('bancos', 'id')->all();
        $this->areas = DB::table('dir_area_trabajo')->pluck('nombre_campana', 'id')->all();
        $this->libranzas = DB::table('dir_libranza')->pluck('libranzas', 'id')->all();
        $this->carteras = DB::table('dir_cartera')->pluck('nombre_cartera', 'id')->all();
        $this->nominas = DB::table('dir_nomina')->pluck('nombre_nomina', 'id')->all();
        $this->regiones = DB::table('dir_regiones')->pluck('nombre_region', 'id')->all();
        $this->ciudades = DB::table('dir_ciudades')->pluck('ciudad', 'id')->all();
        $this->parentescos = DB::table('dir_parentescos')->pluck('parentesco', 'id')->all();

        $this->estados = DB::table('dir_estados')
            ->select('id', 'nombre_estado', 'region_id')
            ->get()
            ->keyBy('id')
            ->all();

        $this->skills = DB::table('dir_skill')
            ->select('id', 'nombre_skill', 'cod_ceco', 'nombre_ceco')
            ->get()
            ->keyBy('id')
            ->all();

        $this->zonasTransporte = DB::table('dir_zonas_transporte')
            ->pluck('zonatransporte', 'id')
            ->map(static fn ($value) => ucwords(strtolower((string) $value)))
            ->all();
    }

    /**
     * Yield chunks of records from a Builder, Collection, LazyCollection, or iterable.
     *
     * @return Generator<int, array<int, object>>
     */
    private function iterateChunks(): Generator
    {
        if ($this->personal instanceof EloquentBuilder || $this->personal instanceof QueryBuilder) {
            $baseQuery = $this->personal instanceof EloquentBuilder
                ? (clone $this->personal)->applyScopes()->toBase()
                : clone $this->personal;

            if (
                empty($baseQuery->columns)
                || $baseQuery->columns === ['*']
                || $baseQuery->columns === ['dir_personal.*']
            ) {
                $baseQuery->select(self::SELECT_COLUMNS);
            }

            // Deterministic tie-breaker so OFFSET pagination never drops or duplicates rows
            $baseQuery->orderBy('dir_personal.id', 'ASC');

            $maxLimit = $baseQuery->limit;
            $baseOffset = (int) ($baseQuery->offset ?? 0);
            $fetched = 0;

            while (true) {
                $chunkLimit = self::CHUNK_SIZE;
                if ($maxLimit !== null) {
                    $remaining = $maxLimit - $fetched;
                    if ($remaining <= 0) {
                        break;
                    }
                    $chunkLimit = min($chunkLimit, $remaining);
                }

                $rows = (clone $baseQuery)
                    ->offset($baseOffset + $fetched)
                    ->limit($chunkLimit)
                    ->get()
                    ->all();

                if (empty($rows)) {
                    break;
                }

                $count = count($rows);
                $fetched += $count;

                yield $rows;

                if ($count < $chunkLimit) {
                    break;
                }
            }

            return;
        }

        if ($this->personal instanceof LazyCollection || $this->personal instanceof Collection) {
            foreach ($this->personal->chunk(self::CHUNK_SIZE) as $chunk) {
                yield $chunk->all();
            }

            return;
        }

        $buffer = [];
        foreach ($this->personal as $row) {
            $buffer[] = $row;
            if (count($buffer) >= self::CHUNK_SIZE) {
                yield $buffer;
                $buffer = [];
            }
        }

        if (!empty($buffer)) {
            yield $buffer;
        }
    }

    /**
     * Batch-load leaders (cached across chunks) and CECO assignments for a chunk.
     *
     * @param  array<int, object>  $chunk
     * @return array<int|string, array{cod: string, nombre: string, porcentaje: string}>
     */
    private function preloadChunkRelations(array $chunk): array
    {
        $personalIds = [];
        $missingLeaderIds = [];

        foreach ($chunk as $row) {
            $raw = $row instanceof Model ? $row->getAttributes() : (array) $row;

            if (isset($raw['id'])) {
                $personalIds[] = $raw['id'];
            }

            foreach (['gerente_area_id', 'jefe_inmediato', 'jefe_inmediato_segundo'] as $col) {
                $leaderId = $raw[$col] ?? null;
                if ($leaderId !== null && !array_key_exists($leaderId, $this->leadersCache)) {
                    $missingLeaderIds[$leaderId] = $leaderId;
                }
            }
        }

        if (!empty($missingLeaderIds)) {
            foreach ($missingLeaderIds as $leaderId) {
                $this->leadersCache[$leaderId] = null;
            }

            $leaders = DB::table('dir_personal')
                ->whereIn('id', array_values($missingLeaderIds))
                ->whereNull('deleted_at')
                ->select('id', 'primer_nombre', 'primer_apellido')
                ->get();

            foreach ($leaders as $leader) {
                $this->leadersCache[$leader->id] = $leader->primer_nombre . ' ' . $leader->primer_apellido;
            }
        }

        if (empty($personalIds)) {
            return [];
        }

        $asignados = DB::table('centros_costos_asignados')
            ->whereIn('personal_id', $personalIds)
            ->select('personal_id', 'skill_id', 'porcentaje')
            ->get();

        $grouped = [];
        foreach ($asignados as $item) {
            $skill = $this->skills[$item->skill_id] ?? null;
            if ($skill === null) {
                continue;
            }

            $pid = $item->personal_id;
            $grouped[$pid]['cod'][] = $skill->cod_ceco;
            $grouped[$pid]['nombre'][] = $skill->nombre_ceco;
            $grouped[$pid]['porcentaje'][] = number_format((float) ($item->porcentaje ?? 0));
        }

        $cecosByPersonal = [];
        foreach ($grouped as $pid => $parts) {
            $cecosByPersonal[$pid] = [
                'cod' => implode('|', $parts['cod']),
                'nombre' => implode('|', $parts['nombre']),
                'porcentaje' => implode('|', $parts['porcentaje']),
            ];
        }

        return $cecosByPersonal;
    }
}
