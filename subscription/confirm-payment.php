<?php
// CLI saja: konfirmasi pembayaran paket lewat transfer bank manual.
//
//   php subscription/confirm-payment.php                 -> daftar pembayaran yang belum dikonfirmasi
//   php subscription/confirm-payment.php <payment_id>    -> tandai lunas, aktifkan paket, buka akun
//
// Jalankan setelah mutasi rekening (billing.bank_account) menunjukkan transfer dengan nominal dan
// berita transfer (order_id) yang sesuai. Tidak bisa dipanggil lewat HTTP.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/account_verification.php';

$paymentId = trim((string)($argv[1] ?? ''));

if ($paymentId === '') {
    $res = mysqli_query($conn, "SELECT id, order_id, company_id, amount, status, created_at, expires_at
        FROM " . APP_SCHEMA . ".subscription_payment
        WHERE status IN ('pending', 'expired')
        ORDER BY created_at ASC");
    $rows = $res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [];
    if (!$rows) {
        echo "Tidak ada pembayaran yang menunggu konfirmasi.\n";
        exit(0);
    }
    printf("%-22s %-20s %-38s %12s  %-8s %s\n", 'payment_id', 'order_id (berita)', 'company_id', 'nominal', 'status', 'dibuat');
    foreach ($rows as $r) {
        printf("%-22s %-20s %-38s %12s  %-8s %s\n", $r['id'], $r['order_id'], $r['company_id'],
            number_format((int)$r['amount'], 0, ',', '.'), $r['status'], $r['created_at']);
    }
    exit(0);
}

$pid = mysqli_real_escape_string($conn, $paymentId);
$now = date('Y-m-d H:i:s');

mysqli_begin_transaction($conn);
try {
    $res     = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".subscription_payment WHERE id = '$pid' LIMIT 1 FOR UPDATE");
    $payment = $res ? mysqli_fetch_assoc($res) : null;
    if (!$payment) {
        mysqli_rollback($conn);
        fwrite(STDERR, "Pembayaran {$paymentId} tidak ditemukan.\n");
        exit(1);
    }
    if ($payment['status'] === 'completed') {
        mysqli_rollback($conn);
        echo "Pembayaran {$paymentId} sudah dikonfirmasi sebelumnya.\n";
        exit(0);
    }

    $subscription_id = activateSubscriptionFromPayment($conn, $payment, $now);

    $ok = mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET
            status = 'completed', subscription_id = '$subscription_id', paid_at = '$now', activated_at = '$now', updated_at = '$now'
        WHERE id = '$pid'");
    if (!$ok) throw new RuntimeException('subscription_payment update: ' . mysqli_error($conn));
    // Harus setelah UPDATE di atas: promosi akun melihat activated_at pembayaran ini (AC-31).
    promoteVerifiedAccounts($conn, $payment['company_id']);

    mysqli_commit($conn);
    echo "Pembayaran {$paymentId} dikonfirmasi (sebelumnya: {$payment['status']}). Paket aktif, subscription_id {$subscription_id}.\n";
} catch (\Throwable $e) {
    mysqli_rollback($conn);
    fwrite(STDERR, 'Konfirmasi gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
