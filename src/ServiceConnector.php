<?php

namespace SilverStripe\DocumentConverter;

use CURLFile;
use Psr\Log\LoggerInterface;
use SilverStripe\Assets\Filesystem;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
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
        $unreachable = ['error' => _t(
            __CLASS__ . '.SERVERUNREACHABLE',
            'Could not contact document conversion server. Please try again later ' .
                'or contact your system administrator.',
            'Document Converter process Word documents into HTML.'
        )];
        $failed = ['error' =>  _t(
            __CLASS__ . '.PROCESSFAILED',
            'Could not process document, please double-check you uploaded a .doc or .docx format.',
            'Document Converter processes Word documents into HTML.'
        )];

        if (!$this->getUrl()) {
            $this->log('No URL has been set for the document conversion service. Set DOCVERT_URL or the "url" config.');
            return $unreachable;
        }

        $outzip = tempnam(TEMP_PATH, 'convert');
        $status = $this->sendRequest($outzip);
        if ($status !== 200) {
            unlink($outzip);
            // These mean the service couldn't be used at all. Anything else means it didn't accept the document.
            return in_array($status, [0, 401, 403, 404, 407, 502, 503, 504]) ? $unreachable : $failed;
        }

        // Extract the converted document. This isn't done inside the assets directory, as that's publicly
        // accessible and may already contain files with the same names.
        // you need php zip, e.g. apt-get install php-zip
        $this->outputDir = TEMP_PATH . DIRECTORY_SEPARATOR . uniqid('documentconverter', true);
        Filesystem::makeFolder($this->outputDir);
        $zip = new ZipArchive();
        // An empty response can't be opened as a zip
        if (filesize($outzip) && $zip->open($outzip, ZipArchive::RDONLY) === true) {
            $zip->extractTo($this->outputDir);
            $zip->close();
        }
        unlink($outzip);

        $index = $this->outputDir . '/index.html';
        if (!is_file($index)) {
            $this->log('The document conversion service didn\'t return a zip containing index.html.');
            return $failed;
        }

        return file_get_contents($index);
    }

    /**
     * Send the document to the conversion service, and save the response.
     *
     * @param string $outputPath Where to save the body of the response, which should be a zip.
     * @return int The HTTP status code of the response, or 0 if there wasn't a response.
     */
    protected function sendRequest(string $outputPath): int
    {
        $ch = curl_init();

        $file = new CURLFile(
            $this->fileDescriptor['path'],
            $this->fileDescriptor['mimeType'],
            $this->fileDescriptor['name']
        );

        $out = fopen($outputPath, 'w');
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->getUrl(),
            CURLOPT_USERPWD => sprintf('%s:%s', $this->getUsername(), $this->getPassword()),
            CURLOPT_POST => 1,
            CURLOPT_POSTFIELDS => ['file' => $file],
            CURLOPT_CONNECTTIMEOUT => 25,
            CURLOPT_TIMEOUT => 100,
            CURLOPT_FILE => $out,
        ]);

        $success = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        fclose($out);

        if (!$success) {
            $this->log('Could not contact the document conversion service: ' . $error);
            return 0;
        }
        if ($status !== 200) {
            $this->log('The document conversion service responded with HTTP status ' . $status . '.');
        }
        return $status;
    }

    /**
     * Record the cause of a failure for developers. CMS users are only shown a general message.
     */
    protected function log(string $message): void
    {
        Injector::inst()->get(LoggerInterface::class)->warning($message);
    }
}
