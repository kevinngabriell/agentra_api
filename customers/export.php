<?php
if (!defined('APP_ROUTER')) { http_response_code(404); exit; } // Hanya lewat index.php (AM-02 / AC-23).
// [NEW v1.1] Export customers to XLSX.
// GET /api/v1/customers/export
// Accepts the same filters as GET /api/v1/customers: params (search), customer_type, status.

require_once __DIR__ . '/../helpers/xlsx_writer.php';

// Rows read per query; the workbook is written to disk as they arrive, so there is no row limit (AM-43).
const CUSTOMER_EXPORT_BATCH = 1000;

function exportCustomers($conn, $company_id, array $params, string $username = ''): void {
    $text = fn(string $k) => is_scalar($params[$k] ?? null) ? (string)$params[$k] : '';
    [$where, $args] = customerListFilter($company_id, $text('params'), $text('customer_type'), $text('status'));
    $sql = "SELECT
            customer_id, customer_type, status, source, display_name,
            nik, personal_phone, personal_whatsapp, personal_email,
            company_legal_name, npwp_company, business_type,
            pic_name, pic_phone, pic_whatsapp, pic_email,
            created_at
        FROM {app}.customers
        WHERE $where
        ORDER BY created_at DESC, customer_id
        LIMIT " . CUSTOMER_EXPORT_BATCH . " OFFSET ";

    $customers = dbAll($conn, $sql . '0', $args);
    if (empty($customers)) {
        jsonResponse(200, 'Tidak ada nasabah untuk diekspor', ['data' => []]);
    }

    $xlsx = new XlsxWriter();
    $xlsx->setColWidths([
        0  => 5,   // A  NO
        1  => 30,  // B  NAMA / LEGAL NAME
        2  => 12,  // C  TIPE
        3  => 20,  // D  NIK / NPWP
        4  => 16,  // E  HP
        5  => 16,  // F  WHATSAPP
        6  => 26,  // G  EMAIL
        7  => 22,  // H  PIC (company only)
        8  => 12,  // I  STATUS
        9  => 12,  // J  SUMBER
        10 => 14,  // K  TANGGAL DIBUAT
    ]);

    $xlsx->addRow([null, 'DAFTAR CUSTOMER'], XlsxWriter::S_BOLD);

    $xlsx->addRow([
        'NO', 'NAMA', 'TIPE', 'NIK / NPWP', 'HP', 'WHATSAPP', 'EMAIL',
        'PIC', 'STATUS', 'SUMBER', 'TANGGAL DIBUAT',
    ], XlsxWriter::S_BOLD);

    $no = 1;
    for ($offset = 0; $customers; $offset += CUSTOMER_EXPORT_BATCH) {
        if ($offset > 0) $customers = dbAll($conn, $sql . $offset, $args);
        foreach ($customers as $c) {
            $isCompany = $c['customer_type'] === 'company';

            $name    = $isCompany ? $c['company_legal_name'] : $c['display_name'];
            $idNum   = $isCompany ? $c['npwp_company']        : $c['nik'];
            $phone   = $isCompany ? $c['pic_phone']            : $c['personal_phone'];
            $wa      = $isCompany ? $c['pic_whatsapp']         : $c['personal_whatsapp'];
            $email   = $isCompany ? $c['pic_email']            : $c['personal_email'];
            $pic     = $isCompany ? $c['pic_name']              : null;

            $xlsx->addRow([
                $no++,
                $name ?: $c['display_name'],
                $isCompany ? 'Company' : 'Individual',
                $idNum ?: null,
                $phone ?: null,
                $wa ?: null,
                $email ?: null,
                $pic,
                ucfirst($c['status']),
                ucfirst($c['source']),
                $c['created_at'] ? date('d/m/Y', strtotime($c['created_at'])) : null,
            ]);
        }
    }

    // AM-31: a bulk copy of personal data leaves the system, so who took it is recorded.
    insertAuditLog($conn, (string)$company_id, 'customer', (string)$company_id, 'exported', null,
        ['rows' => $no - 1, 'filters' => array_intersect_key($params, array_flip(['params', 'customer_type', 'status']))], $username);
    $xlsx->output('DAFTAR CUSTOMER.xlsx');
}
