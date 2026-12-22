<?php

namespace SilverStripe\DocumentConverter;

use CURLFile;
use SilverStripe\Assets\Filesystem;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;
use ZipArchive;

/**
 * Utility class hiding the specifics of the document conversion process.
 */
class ServiceConnector
{

    use Configurable;
    use Injectable;

    /**
     * @config
     * @var array Docvert connection username
     */
    private static $username = null;

    /**
     * @config
     * @var array Docvert connection password
     */
    private static $password = null;

    /**
     * @config
     * @var array Docvert service URL
     */
    private static $url = null;

    /**
     * Associative array of:
     * - name: the full name of the file including the extension.
     * - path: the path to the file on the local filesystem.
     * - mimeType
     */
    protected $fileDescriptor;

    /**
     * @var int
     * ID of a SilverStripe\Assets\Folder
     */
    protected $chosenFolderID;

    /**
     * Temporary directory holding the converted document and its images.
     */
    protected ?string $outputDir = null;

    /**
     * @var array instance specific connection details
     */
    protected $docvertDetails = [
        'username' => null,
        'password' => null,
        'url' => null
    ];

    public function __construct($fileDescriptor, $chosenFolderID = null)
    {
        $this->fileDescriptor = $fileDescriptor;
        $this->chosenFolderID = $chosenFolderID;
    }


    /**
     * Retrieves detail in priority order from
     * 1. local instance field
     * 2. Config
     * 3. Environment
     *
     * @param string $detail key name for detail
     * @return string the value for that key
     */
    protected function getDetail($detail)
    {
        $fromDetails = $this->docvertDetails[$detail];
        if ($fromDetails) {
            return $fromDetails;
        }
        
        $fromConfig = $this->config()->get($detail);
        if ($fromConfig) {
            return $fromConfig;
        }

        $fromEnv = Environment::getEnv('DOCVERT_' . strtoupper($detail ?? ''));
        if ($fromEnv) {
            return $fromEnv;
        }
    }

    public function setUsername($username = null)
    {
        $this->docvertDetails['username'] = $username;
        return $this;
    }

    public function getUsername()
    {
        return $this->getDetail('username');
    }

    public function setPassword($password = null)
    {
        $this->docvertDetails['password'] = $password;
        return $this;
    }

    public function getPassword()
    {
        return $this->getDetail('password');
    }

    public function setUrl($url = null)
    {
        $this->docvertDetails['url'] = $url;
        return $this;
    }

    public function getUrl()
    {
        return $this->getDetail('url');
    }

    /**
     * Get the temporary directory containing the images which came along with the document.
     * Image paths in the imported content are relative to this directory.
     */
    public function getOutputDir(): ?string
    {
        return $this->outputDir;
    }

    /**
     * Remove any temporary files. Should be called once the imported content has been processed.
     */
    public function cleanup(): void
    {
        if ($this->outputDir && is_dir($this->outputDir)) {
            Filesystem::removeFolder($this->outputDir);
        }
        $this->outputDir = null;
    }

    public function import()
    {
        $ch = curl_init();

        $file = new CURLFile(
            $this->fileDescriptor['path'],
            $this->fileDescriptor['mimeType'],
            $this->fileDescriptor['name']
        );

        curl_setopt_array($ch, [
            CURLOPT_URL => $this->getUrl(),
            CURLOPT_USERPWD => sprintf('%s:%s', $this->getUsername(), $this->getPassword()),
            CURLOPT_POST => 1,
            CURLOPT_POSTFIELDS => ['file' => $file],
            CURLOPT_CONNECTTIMEOUT => 25,
            CURLOPT_TIMEOUT => 100,
        ]);

        $outzip = tempnam(TEMP_PATH, 'convert');
        $out = fopen($outzip, 'w');
        curl_setopt($ch, CURLOPT_FILE, $out);
        $returnValue = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($out);

        if (!$returnValue || ($status != 200)) {
            unlink($outzip);
            return ['error' => _t(
                __CLASS__ . '.SERVERUNREACHABLE',
                'Could not contact document conversion server. Please try again later ' .
                    'or contact your system administrator.',
                'Document Converter process Word documents into HTML.'
            )];
        }

        // Extract the converted document. This isn't done inside the assets directory, as that's publicly
        // accessible and may already contain files with the same names.
        // you need php zip, e.g. apt-get install php-zip
        $this->outputDir = TEMP_PATH . DIRECTORY_SEPARATOR . uniqid('documentconverter', true);
        Filesystem::makeFolder($this->outputDir);
        $zip = new ZipArchive();
        if ($zip->open($outzip) === true) {
            $zip->extractTo($this->outputDir);
            $zip->close();
        }
        unlink($outzip);

        $index = $this->outputDir . '/index.html';
        if (!file_exists($index)) {
            return ['error' =>  _t(
                __CLASS__ . '.PROCESSFAILED',
                'Could not process document, please double-check you uploaded a .doc or .docx format.',
                'Document Converter processes Word documents into HTML.'
            )];
        }

        return file_get_contents($index);
    }
}
