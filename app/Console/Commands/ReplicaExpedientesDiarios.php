<?php

namespace App\Console\Commands;

use App\Exports\Personal\PersonalCecosExport;
use App\Exports\ArchiveRequiredCampaing;
use App\Models\personal\PersonalModel;
use App\Models\personal\CarteraModel;

use Carbon\Carbon;
use Exception;
use Illuminate\Console\Command;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;


class ReplicaExpedientesDiarios extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'infinity:replicaExpedientesDiarios';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Genera un CSV con los expedientes del personal con frecuencia diaria';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        try
        {

            Log::info("[replicaExpedientesDiarios] Iniciando Generacion de Archivo de Campañas Activas ");           
            $carteras = CarteraModel::where('area_trabajo_id', 2)->orderBy('nombre_cartera', 'ASC')->cursor();
            $fileRequired = 'formato_carga_requeridos.xlsx';
            Excel::store(new ArchiveRequiredCampaing($carteras), $fileRequired, 'public');
            Log::info("[replicaExpedientesDiarios] Archivo de campañas generado exitosamente ");

            
            Log::info("[replicaExpedientesDiarios] Generando replica de expedientes");
            $fechaactual = Carbon::now();
            $dia = $fechaactual->copy()->subdays(1)->format('d');
            $mes = $fechaactual->copy()->subdays(1)->format('m');
            $anio = $fechaactual->copy()->subdays(1)->format('Y');

            $result = PersonalModel::where('area_trabajo_id', '2')->orderby('primer_nombre', 'ASC')->cursor();

            $filePath = $anio . '/' . $mes . '/' . $anio . '_' . $mes . '_' . $dia . '_ReplicaExpedientesDiarios.csv';
            if (!Storage::disk('replicalp')->exists($filePath))
            {
                // Forzamos visibilidad pública si necesitas que otros usuarios o procesos los lean fácilmente,
                // o mantenemos la lógica asegurando que el directorio tenga permisos correctos.
                Excel::store(new PersonalCecosExport($result), $filePath, 'replicalp');
                Log::info("[replicaExpedientesDiarios] Replica de expedientes diarios finalizada ");
                $this->info('Replica de expedientes diarios finalizada');
                return true;
            }
            else
            {
                Log::info("[replicaExpedientesDiarios] Ya existe una replica de expedientes almacenada ");
                $this->info('Ya existe una replica de expedientes almacenada');
                return false;
            }
        }
        catch (\Exception $e)
        {
            Log::error("[replicaExpedientesDiarios] Error crítico: " . $e->getMessage(), [
                'filePath' => $filePath ?? null,
                'trace' => $e->getTraceAsString(),
            ]);
            $this->error($e->getMessage());
            return false;
        }
    }
}
