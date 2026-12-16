<?php

namespace Opencontent\Opendata\Api\AttributeConverter;

use eZContentObjectAttribute;
use eZContentClassAttribute;
use eZSys;
use eZFile;
use eZHTTPTool;
use eZURI;
use eZDir;
use Opencontent\Opendata\Api\Exception\InvalidInputException;
use Opencontent\Opendata\Api\PublicationProcess;

class File extends Base
{
    private static $enableSslVerify = true;

    private static $requestCookie = null;

    public function get(eZContentObjectAttribute $attribute)
    {
        $content = parent::get($attribute);
        if ($attribute instanceof eZContentObjectAttribute
            && $attribute->hasContent()
        ) {
            /** @var \eZBinaryFile $file */
            $file = $attribute->content();

            $url = 'content/download/' . $attribute->attribute('contentobject_id')
                . '/' . $attribute->attribute('id')
                . '/' . $attribute->attribute('version')
                . '/' . urlencode($file->attribute('original_filename'));
            eZURI::transformURI($url, true, 'full');

            $content['content'] = [
                'filename' => $file->attribute('original_filename'),
                'url' => $url,
            ];
        }

        return $content;
    }

    public function set($data, PublicationProcess $process)
    {
        if (!is_array($data)) {
            $data = [
                'url' => null,
                'file' => null,
                'filename' => null,
            ];
        }

        if (!isset($data['url'])) {
            $data['url'] = null;
        }

        if (!isset($data['file'])) {
            $data['file'] = null;
        }

        $path = null;
        if (isset($data['filename'])) {
            $path = $this->getTemporaryFilePath($data['filename'], self::fixUrlIfNeeded($data['url']), $data['file']);
        }

        return $path;
    }

    public static function validate($identifier, $data, eZContentClassAttribute $attribute)
    {
        if ($data) {
            if (is_array($data)) {
                if (!isset($data['filename'])) {
                    throw new InvalidInputException('Missing filename', $identifier, $data);
                }

                if (isset($data['url']) && !self::getDataByURL(self::fixUrlIfNeeded($data['url']), true)) {
                    throw new InvalidInputException(
                        'Url ' . self::fixUrlIfNeeded($data['url']) . ' not responding',
                        $identifier,
                        $data
                    );
                }

                if (isset($data['file'])
                    && !(base64_encode(base64_decode($data['file'], true)) === $data['file'])
                ) {
                    throw new InvalidInputException('Invalid base64 encoding', $identifier, $data);
                }
            } else {
                throw new InvalidInputException('Invalid data format', $identifier, $data);
            }
        }
    }

    protected static function fixUrlIfNeeded($url)
    {
        if (empty($url) || !is_string($url)) {
            return $url;
        }

        $url = trim($url);
        $name = basename($url);
        if (strpos($name, ' ') !== false) {
            $url = str_replace($name, urlencode($name), $url);
        }

        return $url;
    }

    public function type(\eZContentClassAttribute $attribute)
    {
        return [
            'identifier' => 'file',
            'format' => [
                'url' => 'public http uri',
                'file' => 'base64 encoded file (url alternative)',
                'filename' => 'string',
            ],
        ];
    }

    protected function getTemporaryFilePath($filename, $url = null, $fileEncoded = null)
    {
        $data = null;
        if ($url !== null) {
            $binary = self::getDataByURL($url);
            eZFile::create($filename, self::tempDir(), $binary);
            $data = self::tempDir() . $filename;
        } elseif ($fileEncoded !== null) {
            $binary = base64_decode($fileEncoded);
            eZFile::create($filename, self::tempDir(), $binary);
            $data = self::tempDir() . $filename;
        }

        return $data;
    }

    public static function getDataByURL($url, $justCheckURL = false)
    {
        $ch = curl_init($url);
        curl_setopt_array(
            $ch,
            [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
            ]
        );
        $ini = \eZINI::instance();
        if ($justCheckURL) {
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_FAILONERROR, true);
            curl_setopt($ch, CURLOPT_NOBODY, true);
        }
        //curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
        if (!self::$enableSslVerify) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        }
        if (self::$requestCookie){
            curl_setopt($ch, CURLOPT_COOKIE, self::$requestCookie);
        }
        $result = curl_exec($ch);
        curl_close($ch);

        return $justCheckURL ? $result !== false : $result;
    }

    public static function enableSslVerify()
    {
        self::$enableSslVerify = true;
    }

    public static function disableSslVerify()
    {
        self::$enableSslVerify = false;
    }

    public static function useCookie($cookie)
    {
        self::$requestCookie = $cookie;
    }

    /**
     * Secondi dopo i quali un residuo in cache/tmp (di una richiesta interrotta) viene considerato abbandonato.
     */
    const STALE_TEMP_SECONDS = 3600;

    /**
     * @var string|null identificativo della cartella temporanea di questa richiesta/processo
     */
    private static $requestTempId;

    public static function clean()
    {
        // Cancella solo la cartella temporanea di questa richiesta: prima si svuotava tutta cache/tmp
        // e, con richieste concorrenti, si perdevano i file caricati ma non ancora salvati dalle altre.
        if (self::$requestTempId !== null) {
            eZDir::recursiveDelete(self::requestTempDir());
            self::$requestTempId = null;
        }
        self::removeStaleTemporaryEntries();
    }

    protected static function tempDir()
    {
        //return sys_get_temp_dir()  . eZSys::fileSeparator();
        return self::requestTempDir();
    }

    /**
     * Cartella temporanea della richiesta corrente (cache/tmp/<id>/), con barra finale.
     * Condivisa da File, Image e Relations dentro la stessa richiesta, ma non tra richieste diverse.
     *
     * @return string
     */
    public static function requestTempDir()
    {
        if (self::$requestTempId === null) {
            self::$requestTempId = bin2hex(random_bytes(8));
        }
        $path = eZDir::path([eZSys::cacheDirectory(), 'tmp', self::$requestTempId], true);
        eZDir::mkdir($path, false, true);

        return $path;
    }

    /**
     * Rimuove da cache/tmp le voci non toccate da oltre un'ora: residui di richieste terminate in errore
     * (e file sciolti lasciati dalle versioni precedenti). Non lancia mai eccezioni.
     */
    private static function removeStaleTemporaryEntries()
    {
        $root = eZDir::path([eZSys::cacheDirectory(), 'tmp'], true);
        $entries = @scandir($root);
        if (!is_array($entries)) {
            return;
        }
        $limit = time() - self::STALE_TEMP_SECONDS;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $entryPath = $root . $entry;
            $mtime = @filemtime($entryPath);
            if ($mtime === false || $mtime > $limit) {
                continue;
            }
            if (is_dir($entryPath) && !is_link($entryPath)) {
                eZDir::recursiveDelete($entryPath);
            } else {
                @unlink($entryPath);
            }
        }
    }

    public function toCSVString($content, $params = null)
    {
        if (is_array($content) && isset($content['url'])) {
            return $content['url'];
        }

        return '';
    }

    public function onPublishNullData(
        eZContentObjectAttribute $attribute,
        PublicationProcess $process
    ): bool {
        $attribute->dataType()->deleteStoredObjectAttribute($attribute, $attribute->attribute('version'));
        return true;
    }

}
