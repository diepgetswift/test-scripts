<?php

namespace DBP\View\ModelView;

/**
 * Credits report
 */
class Credits extends \DBP\View\ModelView\AModelView
{
    /**
     * @inheritdoc
     */
    public function __construct($view_id, array $params = array())
    {
        $params = array(
            'name'             => 'report_credits',
            'add_select_field' => 'login',
            'sort_by'          => 'name',
            'url'              => 'reports.php?report_type=credits',
            'main'             => 'name',
            'display_fields'   => array(
                'name', 'route', 'date', 'notes', 'frequency', 'amount', 'total_credit', 'order_id', 'order_total', 'credit_used'
            ),
            'model' => array(
                'name'         => 'processUsername',
                'route'        => 'string_nl2br',
                'date'         => 'date',
                'notes'        => 'string',
                'amount'       => 'currency',
                'total_credit' => 'currency',
                'order_id'     => 'string_nl2br',
                'order_total'  => 'currency',
                'credit_used'  => 'currency',
                'frequency'    => 'string',
            ),
            'totals'           => array(
                'amount' => 'SUM(payment_value)',
            ),
            'actions'          => array(
                'email_selected' => array(
                    'type'     => 'generic',
                    'function' => 'emailSelected',
                    'params'   => array(
                        'credits_email',
                    ),
                ),
            ),
        );

        parent::__construct($view_id, $params);
    }

    /**
     * @inheritdoc
     */
    public function buildQuery(array $arguments = array())
    {
        global $sql_tbl;

        $conditions = array(
            "c.usertype = 'C'"
        );
        $add_tbl = "";
        $total_credits = 0;

        if ($arguments['active_only'] == 'Y') {
            $conditions[] = "c.user_active = 'Y'";

        } elseif ($arguments['active_only'] == 'N') {
            $conditions[] = "c.user_active != 'Y'";
        }

        if ($arguments['routes']) {
            $add_tbl .= "INNER JOIN $sql_tbl[users_routes] ur ON c.login = ur.login AND ur.route_id IN ('".implode("','", $arguments['routes'])."')";
        }

        if (!empty($arguments['frequency'])) {
            $conditions[] = "uc.frequency = '" . db_escape($arguments['frequency']) . "'";
        }

        $report_date = func_set_time_on_date(func_strtotime($arguments['report_date']), 23, 59, 59);
        $from_date = func_set_time_on_date(func_strtotime($arguments['from_date']), 0, 0, 0);

        $this->setQuery ("
            SELECT
                p.payment_date AS date,
                c.login,
                CONCAT(c.firstname, ' ', c.lastname, ' (', c.email, ')') AS name,
                (SELECT GROUP_CONCAT(DISTINCT IFNULL(route_r.route_name,'') SEPARATOR \"\n\") FROM $sql_tbl[routes] route_r, $sql_tbl[users_routes] route_ur WHERE route_r.route_id = route_ur.route_id AND route_ur.login = c.login) AS route,
                p.payment_value AS amount,
                uc.frequency AS frequency,
                p.payment_notes AS notes,
                p.payment_extra as extras,
                (SELECT SUM(tc.payment_value) FROM $sql_tbl[payments] tc WHERE tc.payment_login = c.login AND tc.payment_type = 'T' AND tc.payment_value >= 0 AND tc.payment_date >= '" . $from_date . "' AND tc.payment_date <= '" . $report_date . "') AS total_credit

            FROM
                $sql_tbl[customers] c
            INNER JOIN $sql_tbl[payments] p ON c.login = p.payment_login AND p.payment_type = 'T' AND p.payment_value >= 0 AND p.payment_date >= '" . $from_date . "' AND p.payment_date<='" . $report_date . "'
            LEFT JOIN $sql_tbl[user_credit] uc ON uc.login = p.payment_login
            $add_tbl
            WHERE
                " . implode (" AND ", $conditions) . "
        ");
    }

    public function prepareData($data) {
        foreach ($data as $index => $row) {
            $startDate = $row['date'];
            // One period of the customer's frequency, same lengths as RecreateExpiredCredit
            $periods = [
                'weekly'    => '+7 days',
                'bi-weekly' => '+14 days',
                'monthly'   => '+1 month',
            ];
            $period = $periods[$row['frequency']] ?? $periods['weekly'];
            $endDate = strtotime($period, func_set_time_on_date($startDate)) - 1;

            $extras = json_decode($row['extras'], true);
            if (!empty($extras['end_date'])) {
                $savedEndDate = func_set_time_on_date($extras['end_date'], 23, 59, 59);
                // Admin saves could store an end_date before the payment (DBP-10641): ignore it
                if ($savedEndDate > $startDate) {
                    $endDate = $savedEndDate;
                }
            }
            unset($data[$index]['extras']);

            $orders = db_query_builder()
                    ->select('orderid, total')
                    ->from('orders')
                    ->where('login = :login')
                    ->andWhere('date > :start_date AND date < :end_date')
                    ->orderBy('date')
                    ->setParameter('login', $row['login'])
                    ->setParameter('start_date', $startDate)
                    ->setParameter('end_date', $endDate)
                    ->fetchAll();
            $data[$index]['order_id'] = implode("\n", array_column($orders, 'orderid'));
            $data[$index]['order_total'] = array_sum(array_column($orders, 'total'));
            $creditUsed = db_query_builder()
                    ->select('sum(payment_value)')
                    ->from('payments')
                    ->where('payment_login = :login')
                    ->andWhere('payment_date > :start_date AND payment_date < :end_date')
                    ->andWhereIn('payment_type', ['U', 'D'])
                    ->setParameter('login', $row['login'])
                    ->setParameter('start_date', $startDate)
                    ->setParameter('end_date', $endDate)
                    ->fetchCell() ?: 0;
            $data[$index]['credit_used'] = min($row['amount'], abs($creditUsed));

        }
        return $data;
    }

}
