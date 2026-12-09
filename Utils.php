<?php

function removeNullValue(&$params) {
    foreach ($params as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        }
    }
}

function getBaseString($params) {
    removeNullValue($params);
    ksort($params);
    $baseString = '';
    $i = 0;
    $len = count($params);
    foreach ($params as $k => $v) {
        $i++;
        $baseString .= "$k=$v";
        if ($i < $len) {
            $baseString .= '&';
        }
    }
    return $baseString;
}

function httpPost($url, $data) {
    $curl = curl_init();

    $jsonData = json_encode($data);

    curl_setopt_array($curl, [
        CURLOPT_URL => $url,
        CURLOPT_POST => 1,
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_SSL_VERIFYPEER => true,  // verify server certificate; set CURLOPT_CAINFO if a custom CA bundle is needed
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POSTFIELDS => $jsonData,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json; charset=utf-8',
            'Content-Length: ' . strlen($jsonData),
            'Cache-Control: no-cache',
            'Pragma: no-cache'
        ],
    ]);

    $res = curl_exec($curl);
    $errorno = curl_errno($curl);
    $resp = ['code' => 200, 'msg' => 'ok', 'success' => true, 'data' => null];

    if ($errorno) {
        $resp['code'] = 500;
        $resp['msg'] = 'errorno=' . $errorno . ', err=' . curl_error($curl);
        $resp['success'] = false;
        return json_encode($resp);
    }

    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($code !== 200) {
        $resp['code'] = $code;
        $resp['msg'] = $res;
        $resp['success'] = false;
        return json_encode($resp);
    }

    unset($curl);
    return $res;
}

/**
 * POST $data as JSON; the response body is streamed into $filePath . '.part' (CURLOPT_FILE, not kept in memory).
 * text/csv: verified by verifyCsvFile, renamed to $filePath when complete; otherwise read back as a JSON error and the file removed.
 * CURLOPT_TIMEOUT 660 is the total time of the request (a CSV export ends within 600 seconds).
 * returns ['status' => http status (0 when no response), 'csv' => bool, 'jsonBody' => JSON error or null,
 *          'complete' => bool, 'rowCount' => data rows, 'endCount' => n of #END or null,
 *          'message' => reason when incomplete, 'filePath' => $filePath when complete, else the .part file (null when not CSV)]
 */
function httpPostCsvToFile($url, $data, $filePath) {
    $result = ['status' => 0, 'csv' => false, 'jsonBody' => null, 'complete' => false,
        'rowCount' => 0, 'endCount' => null, 'message' => null, 'filePath' => null];
    $partFile = $filePath . '.part';
    $fp = fopen($partFile, 'wb');
    if ($fp === false) {
        $result['message'] = 'cannot open file ' . $partFile;
        return $result;
    }

    $curl = curl_init();
    $jsonData = json_encode($data);
    curl_setopt_array($curl, [
        CURLOPT_URL => $url,
        CURLOPT_POST => 1,
        CURLOPT_FILE => $fp,
        CURLOPT_SSL_VERIFYPEER => true,  // verify server certificate; set CURLOPT_CAINFO if a custom CA bundle is needed
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POSTFIELDS => $jsonData,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 660,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json; charset=utf-8',
            'Content-Length: ' . strlen($jsonData),
            'Cache-Control: no-cache',
            'Pragma: no-cache'
        ],
    ]);

    curl_exec($curl);
    $errorno = curl_errno($curl);
    $error = curl_error($curl);
    $result['status'] = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $contentType = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    unset($curl);
    fclose($fp);

    $result['csv'] = strpos($contentType, 'text/csv') !== false;
    if (!$result['csv']) {
        // no response, or an error before streaming starts (small JSON)
        $result['jsonBody'] = $result['status'] === 0 ? null : file_get_contents($partFile);
        $result['message'] = $errorno ? 'errorno=' . $errorno . ', err=' . $error : 'not a CSV response';
        unlink($partFile);
        return $result;
    }

    $result = array_merge($result, verifyCsvFile($partFile));
    if ($errorno) {
        // the server drops the connection after #ERROR or on failure; keep what was received
        $result['complete'] = false;
        $result['message'] = 'transfer broken: errorno=' . $errorno . ', err=' . $error
            . ($result['message'] === null ? '' : '; ' . $result['message']);
    }
    if ($result['complete']) {
        if (!rename($partFile, $filePath)) {
            // move failed (target is a directory, not writable, ...): keep the verified .part file
            $err = error_get_last();
            $result['complete'] = false;
            $result['message'] = 'cannot move CSV to ' . $filePath . ($err ? ': ' . $err['message'] : '');
            $result['filePath'] = $partFile;
            return $result;
        }
        $result['filePath'] = $filePath;
    } else {
        $result['filePath'] = $partFile;
    }
    return $result;
}

/**
 * reads the CSV file row by row (fgetcsv, a line break inside a quoted field does not end a row);
 * complete means the last row is "#END,n" and n equals the data rows.
 * returns ['complete' => bool, 'rowCount' => data rows, 'endCount' => n or null, 'message' => reason or null]
 */
function verifyCsvFile($file) {
    $rows = 0;
    $lastRow = null;
    $fh = fopen($file, 'rb');
    while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if ($row === [null]) {
            continue; //blank line
        }
        $rows++;
        $lastRow = $row;
    }
    fclose($fh);

    $first = $lastRow === null ? '' : $lastRow[0];
    if ($first === '#END') {
        //data rows = all rows - header - #END
        $dataRows = $rows - 2;
        $endCount = isset($lastRow[1]) && ctype_digit(trim($lastRow[1])) ? (int)trim($lastRow[1]) : null;
        if ($endCount === null) {
            return ['complete' => false, 'rowCount' => $dataRows, 'endCount' => null, 'message' => 'invalid #END line: ' . implode(',', $lastRow)];
        }
        $complete = $endCount === $dataRows;
        return ['complete' => $complete, 'rowCount' => $dataRows, 'endCount' => $endCount,
            'message' => $complete ? null : "#END count $endCount does not match data rows $dataRows"];
    }
    //data rows = all rows - header - (#ERROR line if any)
    $isError = strpos($first, '#ERROR') === 0;
    return ['complete' => false, 'rowCount' => max(0, $rows - 1 - ($isError ? 1 : 0)), 'endCount' => null,
        'message' => $isError ? implode(',', $lastRow) : 'no #END (export timed out after 600 seconds or connection closed)'];
}

function hmacSha256($data, $secretKey) {
    return hash_hmac('sha256', $data, $secretKey);
}

function getRSASign($content, $privateKey) {
    $key = openssl_pkey_get_private($privateKey);
    if (!$key) {
        throw new Exception("Invalid RSA private key");
    }

    openssl_sign($content, $signature, $key, OPENSSL_ALGO_SHA256);
    return base64_encode($signature);
}

function verifyRSASign($content, $sign, $publicKey) {
    $key = openssl_pkey_get_public($publicKey);
    if (!$key) {
        throw new Exception("Invalid RSA public key");
    }

    return openssl_verify($content, base64_decode($sign), $key, OPENSSL_ALGO_SHA256) === 1;
}

function genKey() {
    $res = openssl_pkey_new([
        'private_key_bits' => 1024,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    openssl_pkey_export($res, $privateKey);
    $keyDetails = openssl_pkey_get_details($res);
    $publicKey = $keyDetails['key'];

    return [
        'privKey' => $privateKey,
        'pubKey' => $publicKey
    ];
}