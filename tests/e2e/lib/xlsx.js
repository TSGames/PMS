/**
 * Writes a minimal XLSX file for import tests.
 *
 * Cells are given per row as { col: 'A', value, kind } with kind
 * "string" (shared string), "inline", "date" (Excel serial with a date
 * format) or "time" (fraction of a day with a time format). Columns that
 * are not listed stay absent - like empty cells in a real file.
 */

const { execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

/** Excel serial number of an ISO date. */
function serial(iso) {
  return Math.round((Date.parse(`${iso}T00:00:00Z`) - Date.parse('1899-12-30T00:00:00Z')) / 864e5);
}

function writeXlsx(rows) {
  const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'pms-xlsx-')), 'termine.xlsx');
  execFileSync('php', ['-r', `
    $rows = json_decode($argv[2], true);
    $strings = [];
    $sheet = '';
    foreach ($rows as $r => $cells) {
      $sheet .= '<row r="' . ($r + 1) . '">';
      foreach ($cells as $c) {
        $ref = $c['col'] . ($r + 1);
        $v = htmlspecialchars((string)$c['value'], ENT_XML1);
        switch ($c['kind'] ?? 'string') {
          case 'inline': $sheet .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . $v . '</t></is></c>'; break;
          case 'date': $sheet .= '<c r="' . $ref . '" s="1"><v>' . $v . '</v></c>'; break;
          case 'time': $sheet .= '<c r="' . $ref . '" s="2"><v>' . $v . '</v></c>'; break;
          default: $strings[] = $v; $sheet .= '<c r="' . $ref . '" t="s"><v>' . (count($strings) - 1) . '</v></c>';
        }
      }
      $sheet .= '</row>';
    }
    $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $zip = new ZipArchive();
    $zip->open($argv[1], ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook ' . $ns . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Termine" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0"?><styleSheet ' . $ns . '><cellXfs count="3"><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="20"/></cellXfs></styleSheet>');
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst ' . $ns . '>' . implode('', array_map(fn($s) => '<si><t>' . $s . '</t></si>', $strings)) . '</sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet ' . $ns . '><sheetData>' . $sheet . '</sheetData></worksheet>');
    $zip->close();
  `, file, JSON.stringify(rows)]);
  return file;
}

module.exports = { writeXlsx, serial };
