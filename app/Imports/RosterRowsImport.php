<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;

/**
 * Reads an uploaded "Jadwal Absensi" sheet into raw indexed rows for
 * {@see Excel::toArray()}; parsing and validation live in
 * RosterImport.
 *
 * Cells are bound as strings so an employee number or a shift code made of
 * digits keeps its leading zeros.
 */
final class RosterRowsImport extends StringValueBinder implements WithCustomValueBinder {}
