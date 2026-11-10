<?php
require_once("Utils.php");
require_once("ApiV2.php");

const QUERY_ORDER_RECORD_URL = 'https://open-v2.chippaytest.com/cola/apiOpen/merchant/queryOrderRecord';
const RATE_LIMIT_SECONDS = 60; //one query per merchant every 60 seconds

//PEM private key (-----BEGIN PRIVATE KEY-----), the public key must be uploaded as "reconciliation query" type
$privateKey = 'YOUR_PRIVATE_KEY';

//page/pageSize are for JSON only, CSV ignores them
function orderRecordParams($outputType, $page = null, $pageSize = null){
    $params['companyId'] = '12511234561'; //merchantId
    $params['recordType'] = 1; //1 express order, 2 merchant P2P order, 3 deposit order, 4 asset flow
    $params['orderType'] = 1; //recordType 1/2 required, 1 buy, 2 sell
    $params['startTime'] = '2026-10-01 00:00:00'; //UTC+8, inclusive
    $params['endTime'] = '2026-10-31 00:00:00'; //UTC+8, exclusive, range 10 minutes to 31 days
    $params['outputType'] = $outputType; //JSON or CSV
    if ($page !== null) {
        $params['page'] = $page;
        $params['pageSize'] = $pageSize; //1-500
    }
    return $params;
}

//JSON: paged, wait 60 seconds between pages
function queryOrderRecordJson($privateKey, $pageSize = 500){
    $apiV2 = new ApiV2($privateKey);
    for ($page = 1; ; $page++) {
        $resp = json_decode($apiV2->call(QUERY_ORDER_RECORD_URL, orderRecordParams('JSON', $page, $pageSize)), true);
        if ($resp['code'] != 200) {
            echo "error {$resp['code']} {$resp['msg']}\n";
            return;
        }
        $totalCount = $resp['data']['totalCount'];
        echo "page $page records " . count($resp['data']['records']) . " totalCount $totalCount\n";
        if ($page * $pageSize >= $totalCount) {
            return;
        }
        sleep(RATE_LIMIT_SECONDS);
    }
}

//CSV: one request streams all records (no paging) into a file; callCsvToFile checks #END against the data rows
function queryOrderRecordCsv($privateKey){
    $params = orderRecordParams('CSV');
    $filePath = 'order_record_' . $params['recordType'] . '_' . str_replace('-', '', substr($params['startTime'], 0, 10))
        . '_' . str_replace('-', '', substr($params['endTime'], 0, 10)) . '.csv';
    $result = (new ApiV2($privateKey))->callCsvToFile(QUERY_ORDER_RECORD_URL, $params, $filePath);
    if (!$result['csv']) {
        //errors before streaming starts (params, sign, rate limit 8053, busy 6060...) are returned as JSON
        echo "error {$result['status']} {$result['jsonBody']} {$result['message']}\n";
        return false;
    }
    if ($result['complete']) {
        echo "complete, saved {$result['filePath']} count {$result['rowCount']}\n";
        return true;
    }
    //#ERROR, no #END (timeout or connection closed) or count mismatch: discard and query again
    echo "incomplete: {$result['message']}, partial file {$result['filePath']}\n";
    return false;
}

if (realpath($_SERVER["SCRIPT_FILENAME"]) === __FILE__) {
    queryOrderRecordJson($privateKey);
    sleep(RATE_LIMIT_SECONDS);
    queryOrderRecordCsv($privateKey);
}
