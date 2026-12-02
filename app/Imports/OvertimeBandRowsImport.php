<?php

namespace App\Imports;

use Maatwebsite\Excel\Facades\Excel;

/**
 * Reads an uploaded "Tarif Lembur" workbook into raw rows for
 * {@see Excel::toArray()}: every sheet, since the table may sit on any of
 * them. Finding and checking the table lives in OvertimeBandSheet.
 */
final class OvertimeBandRowsImport {}
