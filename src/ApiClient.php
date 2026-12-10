<?php

namespace zsign;

use zsign\OAuth;
use zsign\ZohoSign;
use zsign\UpdateOAuth;

abstract class ApiClient{
        
    const GET    = "GET";
    const POST   = "POST";
    const PUT    = "PUT";
    const DELETE = "DELETE";

    private static $retry_attempts = 0;
    
    public static function callURL( $URL, $method, $queryparams, $postData=[], $MultipartFormData=false, $file_response=false){

        // determine zoho domain and allow authorization. (?)
        return self::makeCall( $URL, $method, $queryparams, $postData, $MultipartFormData, $file_response, false );

    }

    public static function callSignAPI( $api, $method, $queryparams, $postData=[], $MultipartFormData=false, $file_response=false, $authorizedCall = true ){

        $URL = ZohoSign::getCurrentUser()->getBaseURL().$api;

        return self::makeCall( $URL, $method, $queryparams, $postData, $MultipartFormData, $file_response, true );   
    }

    private static function makeCall( $URL, $method, $queryparams, $postData=[], $MultipartFormData, $file_response, $authorizedCall ){
        
        $requestURL = $URL;
        if( isset($queryparams) ){
            if( strpos( $requestURL, "?") === false ){
                $requestURL .= "?".http_build_query($queryparams);
            }else{
                $requestURL .= "&".http_build_query($queryparams);
            }
        }

        $access_token = ZohoSign::getCurrentUser()->getAccessToken();

        if( $authorizedCall && !isset( $access_token ) ){
            $resp = ZohoSign::getCurrentUser()->generateAccessTokenUsingRefreshToken();
            if( !isset($resp) ){
                throw new SignException("Authorization Missing(Access Token/ Refresh Token)", -1);
            }
        }

        $HEADERS = array();
        if( $authorizedCall ){
            array_push( $HEADERS, 'Authorization:Zoho-oauthtoken '.ZohoSign::getCurrentUser()->getAccessToken() );    
        }
        if( isset( $MultipartFormData ) && $MultipartFormData ){
            array_push( $HEADERS, "Content-Type:multipart/form-data");
        }


        $curl = curl_init();

        curl_setopt_array($curl, array(
          CURLOPT_URL => $requestURL,
          CURLOPT_RETURNTRANSFER => true,
          CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
          // CURLOPT_SAFE_UPLOAD => false,
          CURLOPT_MAXREDIRS => 10,
          CURLOPT_CUSTOMREQUEST => $method,
          CURLOPT_HTTPHEADER => $HEADERS
          // ,CURLOPT_VERBOSE   => 1
        )); 

        $path = null;
        $tmp = null;
        $fp = null;
        $headers = array();
        if( $file_response ){
                list( $path, $tmp, $fp ) = self::openDownloadTempFile();

                curl_setopt($curl, CURLOPT_FILE, $fp);
                curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($curl, CURLOPT_HEADERFUNCTION,
                  function($curl, $header) use (&$headers)
                  {
                    $len = strlen($header);
                    $header = explode(':', $header, 2);
                    if (count($header) < 2) // ignore invalid headers
                      return $len;

                    $headers[strtolower(trim($header[0]))][] = trim($header[1]);

                    return $len;
                  }
                );
        }


        if( $MultipartFormData ){
            curl_setopt( $curl, CURLOPT_SAFE_UPLOAD, true); //CHANGED FALSE TO TRUE
        }
        if( ($method == self::POST || $method == self::PUT || $method == self::DELETE) && !empty($postData) ){
            curl_setopt( $curl, CURLOPT_POSTFIELDS, $postData );
        }

        $response   = curl_exec($curl);        
        $status     = curl_getinfo( $curl );    
        
                
        curl_close($curl);

        if( $file_response ){
            if( $fp ){
                fclose($fp);
            }
            if( $status["http_code"] != 200 ){
                $response = ( is_string($tmp) && is_file($tmp) ) ? file_get_contents($tmp) : '';
                self::deleteDownloadTempFile($tmp);
            }
        }

        //$mediaName;
        
        $http_code_msg = "HTTP Code : ".$status["http_code"].". ";

        if( $authorizedCall ){
            //   SIGN API/Authorized call

            if( $status["http_code"]!=401 ){
                self::$retry_attempts = 0;
            }

            switch( $status["http_code"] ){
                
                case 0:
                    throw new SignException( $http_code_msg."Message : Call failed to initiate from client | ", -1 );
                    break;



                case 200:
                    if( $file_response ){
                        self::publishDownload($path, $tmp, $headers);
                        return true;

                    }else{ 
                        $responseJson = json_decode( $response );
                        if( is_object( $responseJson ) && isset( $responseJson->code ) && is_int( $responseJson->code ) && $responseJson->code === 0 ){

                            return $responseJson;

                        }

                        if( is_object( $responseJson ) && isset( $responseJson->message ) ){
                            $errorMessage = self::constructErrorMessageFromAPIResponse( $responseJson );
                            $errorCode = ( isset( $responseJson->code ) && is_int( $responseJson->code ) ) ? $responseJson->code : -1;
                            throw new SignException( $http_code_msg . $errorMessage, $errorCode );
                        }

                        throw new SignException( $http_code_msg . "Unexpected Sign API response", -1 );
                    }
                    break;



                case 400:
                    //Bad Request - HANDLE ZS ERROR CODES
                    if( isset( json_decode( $response )->code ) ){
                        $responseJson =  json_decode($response);
                        $errorMessage = self::constructErrorMessageFromAPIResponse( $responseJson );
                        throw new SignException( $http_code_msg . $errorMessage, $responseJson->code );
                    }else{
                        throw new SignException( $http_code_msg." Bad Request. $method : $requestURL ", -1 );
                    }
                    break;




                case 401:
                    //Unauthorised Access
                    $response = json_decode( $response );

                    if(  $authorizedCall  ){ // if authorized call and 401, refresh token ..
                        // Access token Expired
                        $resp = ZohoSign::getCurrentUser()->generateAccessTokenUsingRefreshToken();
                        // UpdateOAuth::updateAccessToken($resp);
                        if( isset($resp) && self::$retry_attempts==0 ){
                            ++self::$retry_attempts;
                            return self::makeCall( $URL, $method, $queryparams, $postData, $MultipartFormData, $file_response, $authorizedCall  );
                        }else{
                            throw new SignException( $response->message, $response->code );
                        }
                    }
                    else{
                        throw new SignException( $http_code_msg . $response->message, $response->code);
                    }
                    break;



                case 403:
                    //Forbidden
                case 404:
                    //Not-Found
                case 500:
                    //Internal Server
                default:
                    $resp = json_decode( $response );
                    $err = $http_code_msg." | Message : ". ( isset($resp->message) ? $resp->message : $resp ) ." | ";
                    throw new SignException( $err, isset($resp->code) ? $resp->code : -1 );
                    break;

            }
        }else{
            // non authorized call
            $httpObject = new \stdClass();

            $httpObject->status           = $status["http_code"];
            $httpObject->data             = (json_decode( $response )!=null) ? json_decode( $response ) : $response;
            $httpObject->url              = $requestURL;
            $httpObject->method           = $method;
            $httpObject->request_headers  = $HEADERS;
            if( isset($mediaName) ){
                $httpObject->response_headers = $mediaName;
            }

            return $httpObject;
        }
    }

    private static function openDownloadTempFile(){
        $path = ZohoSign::getDownloadPath();

        if( !is_dir($path) ){
            throw new SignException("Unable to write to path($path).", -1);
        }

        $fp = false;
        $tmp = null;
        $oldUmask = umask(0077);
        try {
            foreach( self::tempDirectoryCandidates($path) as $candidate ){
                $tmpDir = $candidate;
                if( $candidate === null ){
                    $tmpDir = self::privateTempDirectory($path);
                    if( $tmpDir === null ){
                        continue;
                    }
                }
                for( $i = 0; $i < 5; $i++ ){
                    $tmp = $tmpDir.DIRECTORY_SEPARATOR.'zsign_'.self::randomTempName().'.tmp';
                    $fp = @fopen($tmp, 'xb');
                    if( $fp !== false ){
                        break 2;
                    }
                }
            }
        } finally {
            umask($oldUmask);
        }

        if( $fp === false ){
            throw new SignException("Unable to create a temporary file.", -1);
        }

        return array( $path, $tmp, $fp );
    }

    private static function tempDirectoryCandidates( $downloadPath ){
        $dirs = array();

        $sys = rtrim( (string) sys_get_temp_dir(), "/\\" );
        if( $sys !== '' && is_dir($sys) ){
            $dirs[] = $sys;
        }

        // null asks the caller to create a private directory after the system temp directory cannot be used.
        $dirs[] = null;

        $download = rtrim($downloadPath, "/\\");
        if( $download !== '' && is_dir($download) ){
            $dirs[] = $download;
        }

        return $dirs;
    }

    private static function privateTempDirectory( $downloadPath ){
        $private = rtrim($downloadPath, "/\\").DIRECTORY_SEPARATOR.'.zsign-tmp';
        if( !is_dir($private) ){
            if( !@mkdir($private, 0700, true) && !is_dir($private) ){
                return null;
            }
            @chmod($private, 0700);
        }
        return is_dir($private) ? $private : null;
    }

    private static function randomTempName(){
        if( function_exists('random_bytes') ){
            try {
                return bin2hex(random_bytes(16));
            } catch( \Exception $e ){
            }
        }

        if( function_exists('openssl_random_pseudo_bytes') ){
            $strong = false;
            $bytes = openssl_random_pseudo_bytes(16, $strong);
            if( $bytes !== false && $strong ){
                return bin2hex($bytes);
            }
        }

        throw new SignException("Unable to create a temporary file.", -1);
    }

    private static function deleteDownloadTempFile( $tmp ){
        if( is_string($tmp) && is_file($tmp) ){
            @unlink($tmp);
        }
    }

    private static function publishDownload( $path, $tmp, $headers ){
        $mediaName = null;
        if( isset($headers['content-disposition'][0]) ){
            $mediaName = substr( explode("=", explode(";", $headers['content-disposition'][0])[1] )[1], 1,-1);
        }

        if( isset($mediaName) ){
            $mediaName = basename( str_replace('\\', '/', urldecode($mediaName)) );
        }

        if( !isset($mediaName) || $mediaName === '' || $mediaName === '.' || $mediaName === '..' ){
            self::deleteDownloadTempFile($tmp);
            throw new SignException("Download response included an invalid file name.", -1);
        }

        $dest = $path.$mediaName;
        if( !rename($tmp, $dest) ){
            // rename fails when the temp directory and the download directory are on different volumes
            if( !copy($tmp, $dest) ){
                self::deleteDownloadTempFile($tmp);
                throw new SignException("Failed to save the downloaded file.", -1);
            }
            self::deleteDownloadTempFile($tmp);
        }
    }

    private static function constructErrorMessageFromAPIResponse( $response ){
        
        // it is possible there are more keys than basic ones.

        $errorMessage = "";

        $responseArr = json_decode( json_encode($response), true );        

        $errorMessage = $response->message;
        
        if( count( $responseArr ) <= 3 ){
            // not code, message, status
            // more keys are present, like error_param : error_key
            $errorMessage = $response->message.". " ;

            foreach ( $responseArr as $key => $value) {
                switch ($key) {
                    case 'code':
                    case 'message':
                    case 'status':
                        break;
                    default:
                        $errorMessage .= "$key : $value. ";
                        break;
                }
            }
        }
        return $errorMessage;
    }

}
