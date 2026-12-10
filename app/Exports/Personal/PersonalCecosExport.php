<?php

namespace App\Exports\Personal;

use Illuminate\Database\Eloquent\Model;

class PersonalCecosExport extends BasePersonalExport
{
    public function headings(): array
    {
        return [
            'Registrado',
            'Nacionalidad',
            'Cedula',
            'RIF',
            'Primer Nombre',
            'Segundo Nombre',
            'Primer Apellido',
            'Segundo Apellido',
            'Email',
            'Nivel Academico',
            'Especialidad',
            'Fecha Nacimiento',
            'Sexo',
            'Tlf. Local',
            'Tlf. Movil',
            'Cant. hijos',
            'Region',
            'Estado',
            'Ciudad',
            'Sector',
            'Direccion',
            'Utiliza Transporte',
            'Horario Transporte',
            'Transporte',
            'Fecha Ingreso',
            'Nomina',
            'Cargo',
            'Estatus Cargo',
            'Nacionalidad Cuenta',
            'CI Titular',
            'Nombre y Apellido del Titular',
            'Banco',
            'Nro Cuenta Bancaria',
            'Todo Ticket Integral',
            'Todo Ticket Alimentacion',
            'Horario',
            'Jornada Laboral',
            'Turno',
            'Esquema Libranzas',
            'Hora de Entrada',
            'Hora de Salida',
            'Sede Laboral',
            'Gerente',
            '1er. Lider Inmediato',
            '2do. Lider Inmediato',
            'Gerencia',
            'Unidad/Campaña',
            'Segmento/skill',
            'Estatus',
            'Firma 1er. Contrato',
            'Finalizacion 1er. Contrato',
            'Firma 2do. Contrato',
            'Finalizacion 2do. Contrato',
            'Tipo de Contrato',
            'Fecha de Egreso',
            'Motivo del Egreso',
            'Fotografia',
            'Cod. CECO',
            'Nombre CECOS',
            'Porcentaje CECO',
            'Usuario_crm_portabilidad',
            'Contacto Emergencia 1',
            'Parentesco contacto emergencia 1',
            'Telefono contacto emergencia 1',
            'Contacto Emergencia 2',
            'Parentesco contacto emergencia 2',
            'Telefono contacto emergencia 2',
            'Contacto Emergencia 3',
            'Parentesco contacto emergencia 3',
            'Telefono contacto emergencia 3',
        ];
    }

    protected function buildRow(object $row, ?array $cecos): array
    {
        $raw = $row instanceof Model ? $row->getAttributes() : (array) $row;

        $columns = $this->buildBaseRow($row, 'd/m/Y h:i:s', '', null);
        $columns[] = $cecos['cod'] ?? '';
        $columns[] = $cecos['nombre'] ?? '';
        $columns[] = $cecos['porcentaje'] ?? '';
        $columns[] = $raw['usuario_crm_portabilidad'] ?? null;

        return array_merge($columns, $this->buildContactColumns($raw));
    }
}
