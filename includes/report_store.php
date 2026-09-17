<?php
require_once __DIR__ . '/db.php';

/**
 * Сохраняет разобранные данные отчёта в БД. Отчёт идентифицируется парой
 * (номер счёта, дата отчёта) — у одного человека может быть несколько счетов
 * ВТБ плюс сводный отчёт «по всем счетам», и все они датируются одним днём.
 * Если отчёт с такими счётом и датой уже есть — старые данные по нему
 * удаляются (каскадно) и записываются заново. Возвращает id записи в reports.
 */
function save_report(array $data, string $originalFilename): int
{
    $pdo = db();
    $meta = $data['meta'];
    if (empty($meta['report_date'])) {
        throw new RuntimeException('В отчёте не найдена дата отчёта — сохранение отменено');
    }
    $accountNumber = $meta['account_number'] ?? 'неизвестный счёт';

    $pdo->beginTransaction();
    try {
        $existing = $pdo->prepare('SELECT id FROM reports WHERE account_number = ? AND report_date = ?');
        $existing->execute([$accountNumber, $meta['report_date']]);
        $existingId = $existing->fetchColumn();
        if ($existingId) {
            $pdo->prepare('DELETE FROM reports WHERE id = ?')->execute([$existingId]);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO reports (account_number, report_date, period_from, period_to, total_value, total_profit, total_profit_pct, original_filename)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $accountNumber, $meta['report_date'], $meta['period_from'], $meta['period_to'],
            $meta['total_value'], $meta['total_profit'], $meta['total_profit_pct'],
            $originalFilename,
        ]);
        $reportId = (int)$pdo->lastInsertId();

        $catStmt = $pdo->prepare(
            'INSERT INTO category_totals (report_id, category, total_value, total_profit, total_profit_pct, raw_text)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($data['categories'] as $c) {
            $catStmt->execute([
                $reportId, $c['category'], $c['total_value'] ?? null,
                $c['total_profit'] ?? null, $c['total_profit_pct'] ?? null, $c['raw'] ?? null,
            ]);
        }

        $holdStmt = $pdo->prepare(
            'INSERT INTO holdings (report_id, category, name, quantity, current_value, value_change_abs,
                value_change_pct, profit, profit_pct, current_price, avg_price, share_pct, industry, country,
                confidence, raw_text)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($data['holdings'] as $h) {
            $holdStmt->execute([
                $reportId, $h['category'], $h['name'], $h['quantity'], $h['current_value'],
                $h['value_change_abs'], $h['value_change_pct'], $h['profit'], $h['profit_pct'],
                $h['current_price'], $h['avg_price'], $h['share_pct'], $h['industry'], $h['country'],
                'high', null,
            ]);
        }
        foreach ($data['unparsed'] as $u) {
            $holdStmt->execute([
                $reportId, $u['category'], '(не удалось разобрать)', null, null,
                null, null, null, null, null, null, null, null, null,
                'low', $u['raw'],
            ]);
        }

        $divStmt = $pdo->prepare(
            'INSERT INTO dividends (report_id, kind, asset_name, amount_rub, amount_usd, amount_eur, payment_date)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($data['dividends'] as $d) {
            $divStmt->execute([
                $reportId, $d['kind'], $d['asset_name'], $d['amount_rub'], $d['amount_usd'],
                $d['amount_eur'], $d['payment_date'],
            ]);
        }

        if (!empty($data['fees'])) {
            $f = $data['fees'];
            $pdo->prepare(
                'INSERT INTO fees (report_id, brokerage_fee, exchange_fee, margin_fee, other_fee, taxes, total)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $reportId, $f['brokerage_fee'], $f['exchange_fee'], $f['margin_fee'],
                $f['other_fee'], $f['taxes'], $f['total'],
            ]);
        }

        if (!empty($data['cash_flows'])) {
            $cf = $data['cash_flows'];
            $pdo->prepare(
                'INSERT INTO cash_flows (report_id, deposit, withdrawal, bank_payout, total)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$reportId, $cf['deposit'], $cf['withdrawal'], $cf['bank_payout'], $cf['total']]);
        }

        $pdo->commit();
        return $reportId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
