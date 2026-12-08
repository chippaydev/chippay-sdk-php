<?php

require_once('Utils.php');

/**
 * v2 版本使用的是非对称签名，使用SHA256WITHRSA,商户端持有私钥，平台持有公钥
 * v2 版本回调验签，使用平台提供的公钥（公钥在文档中有）
 */
class ApiV2{
    
    private $privateKey;

    function __construct($privateKey)
    {
        $this->privateKey = $privateKey;
    }

    function call($url,$params){

        $baseString = getBaseString($params);

        $sign = getRSASign($baseString,$this->privateKey);

        $params['sign'] = $sign;

        return httpPost($url,$params);
    }

    /**
     * for CSV export (e.g. queryOrderRecord outputType=CSV): signs and posts like call,
     * streams the CSV into $filePath . '.part' without holding it in memory, then checks "#END,n" against the data rows;
     * renamed to $filePath only when complete. A JSON error is returned in jsonBody and no file is created.
     * A broken transfer does not throw, it returns complete=false. See httpPostCsvToFile for the returned array
     *
     * @param string $filePath full path of the CSV file, including the file name
     */
    function callCsvToFile($url,$params,$filePath){

        $baseString = getBaseString($params);

        $sign = getRSASign($baseString,$this->privateKey);

        $params['sign'] = $sign;

        return httpPostCsvToFile($url,$params,$filePath);
    }
}