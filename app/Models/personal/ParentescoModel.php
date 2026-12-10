<?php

namespace App\Models\personal;

use Illuminate\Database\Eloquent\Model;
use App\Models\personal\CargoModel;
use App\Models\personal\LibranzasModel;
use App\Models\personal\EstatusModel;
use App\Models\personal\AreatrabajoModel;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\User;
use App\Models\personal\EgresadosModel;
use App\Models\asistencia\AsistenciaOperativaModel;
use App\Models\EstadosModel;
use App\Models\CiudadesModel;

class ParentescoModel extends Model
{
    protected $table = 'dir_parentescos';
}
