<?php

namespace FluentSupport\App\Services\Includes;

use FluentSupport\App\Models\Meta;
use FluentSupport\App\Services\EmailNotification\Settings;
use FluentSupport\Framework\Support\Arr;

class UploadService
{

    public static function copyFileTicketFolder($tempPath, $ticketId)
    {
        if (!file_exists($tempPath)) {
            return false;
        }

        return FileSystem::setSubDir('ticket_' . $ticketId)->copy($tempPath);
    }

    public static function handleTempFileUpload($file)
    {
        self::ensureProtectedUploadDir();


        $uploadInfo = FileSystem::setSubDir('temp_files')->put($file);
        if (!empty($uploadInfo) && is_array($uploadInfo)) {
            return $uploadInfo;
        }

        return new \WP_Error('file_upload_error', __('File upload failed', 'fluent-support'));
    }

    /**
     * Remove EXIF (GPS, camera, date), XMP and IPTC from a stored JPEG, PNG, WebP or GIF, without re-encoding it.
     * On unless the strip_image_metadata business setting is turned off.
     *
     * @param string $filePath
     * @return bool True when the file holds no removable metadata afterwards.
     */
    public static function stripImageMetadata($filePath)
    {
        $isEnabled = Arr::get((new Settings())->globalBusinessSettings(), 'strip_image_metadata') === 'yes';

        if (!apply_filters('fluent_support/strip_image_metadata', $isEnabled, $filePath)) {
            return false;
        }

        return ImageMetaStripper::strip($filePath);
    }

    /**
     * wp_handle_upload callback that FileSystem::put() adds around its own uploads.
     *
     * @param array $fileinfo
     * @return array
     */
    public static function stripUploadedImage($fileinfo)
    {
        $path = Arr::get($fileinfo, 'file_path') ?: Arr::get($fileinfo, 'file');
        if ($path && empty($fileinfo['error'])) {
            self::stripImageMetadata($path);
        }

        return $fileinfo;
    }

    /**
     * Create the plugin's upload folder with a blank index and a deny-all .htaccess.
     */
    public static function ensureProtectedUploadDir()
    {
        $uploadDir = wp_upload_dir();
        $fluentSupportFolder = $uploadDir['basedir'] . DIRECTORY_SEPARATOR . FLUENT_SUPPORT_UPLOAD_DIR;
        if (!file_exists($fluentSupportFolder . DIRECTORY_SEPARATOR . 'index.html')) {
            if (!is_dir($fluentSupportFolder)) {
                @mkdir($fluentSupportFolder, 0755);
            }

            @file_put_contents($fluentSupportFolder . DIRECTORY_SEPARATOR . 'index.html', '');
            @file_put_contents($fluentSupportFolder . DIRECTORY_SEPARATOR . '.htaccess', 'deny from all');
        }
    }

    private function handleUploadToLocal($ticketId, $file)
    {
        $uploadInfo = FileSystem::setSubDir('ticket_' . $ticketId)->put($file);
        if (!empty($uploadInfo) && is_array($uploadInfo)) {
            return $uploadInfo;
        } else {
            return [
                'file_path' => '',
                'url'       => '',
                'name'      => '',
                'type'      => '',
                'size'      => '',
            ];
        }
    }

    /**
     * @param array $file file data from request
     * @param int $ticketId ticket id
     * @return array $uploadedFiles uploaded file data
     */
    public function _handleFileUpload($file, $ticketId)
    {
        $this->uploadedFiles = $this->handleUploadToLocal($ticketId, $file);

        return $this->uploadedFiles;
    }

    /**
     * Download an email attachment into the ticket folder (or temp_files when there's no ticket).
     *
     * @param array $file file data from request
     * @param int $ticketId ticket id
     * @param array $acceptedMimes accepted mime types for file upload
     * @return array|null $uploadedFiles uploaded file data
     */
    public function _handleEmailAttachments($file, $ticketId = null, $acceptedMimes = [])
    {
        $fileContent = $this->requestContentResult($file['url'], $acceptedMimes, $file['filename']);

        if (is_wp_error($fileContent)) {
            $this->reportEmailAttachmentFailure($fileContent, $file, $ticketId);
            return null;
        }

        if (!$fileContent) {
            $error = new \WP_Error(
                'email_attachment_empty_content',
                __('The attachment download returned no content.', 'fluent-support'),
                ['stage' => 'download']
            );
            $this->reportEmailAttachmentFailure($error, $file, $ticketId);
            return null;
        }

        $targetFolder = 'temp_files';

        if ($ticketId) {
            $targetFolder = 'ticket_' . $ticketId;
        }

        $fileData = FileSystem::setSubDir($targetFolder)->putAsContent($file['filename'], $fileContent);

        if (!$fileData || empty($fileData['file'])) {
            $message = __('The attachment could not be written to the upload directory.', 'fluent-support');
            if (is_array($fileData) && !empty($fileData['error'])) {
                $message = $fileData['error'];
            }

            $error = new \WP_Error(
                'email_attachment_write_failed',
                $message,
                ['stage' => 'write']
            );
            $this->reportEmailAttachmentFailure($error, $file, $ticketId);
            return null;
        }

        $contentType = $fileData['type'];
        if (!$contentType) {
            $contentType = $file['contentType'];
        }

        // Shape expected by the cloud upload drivers.
        return [
            'name' => $file['filename'],
            'type' => $contentType,
            'file' => $fileData['file'],
            'url'  => $fileData['url'],
        ];
    }

    /**
     * @param string $contentUrl
     * @param array $acceptedMimes accepted mime types for file upload
     * @param string $filename the attachment's file name, to judge a text/plain file by its extension
     * @return string|null Response body, or null on error, rejected type or non-2xx status.
     */
    public function requestContent($contentUrl, $acceptedMimes = [], $filename = '')
    {
        $result = $this->requestContentResult($contentUrl, $acceptedMimes, $filename);

        return is_wp_error($result) ? null : $result;
    }

    /**
     * @param string $contentUrl
     * @param array $acceptedMimes accepted mime types for file upload
     * @param string $filename the attachment's file name, to judge a text/plain file by its extension
     * @return string|\WP_Error Response body, or an error describing why it could not be fetched.
     */
    private function requestContentResult($contentUrl, $acceptedMimes = [], $filename = '')
    {
        $response = wp_safe_remote_request($contentUrl, [
            'method'  => 'GET',
            'timeout' => 30
        ]);

        if (is_wp_error($response)) {
            return new \WP_Error(
                'email_attachment_download_failed',
                $response->get_error_message(),
                ['stage' => 'download']
            );
        }

        $responseCode = wp_remote_retrieve_response_code($response);
        if ($responseCode >= 300) {
            return new \WP_Error(
                'email_attachment_http_error',
                sprintf(
                    __('The attachment download failed with HTTP status %d.', 'fluent-support'),
                    $responseCode
                ),
                ['stage' => 'download']
            );
        }

        // A text type usually arrives with a charset (`text/markdown; charset=utf-8`).
        $contentType = strtolower(trim(explode(';', (string) wp_remote_retrieve_header($response, 'content-type'))[0]));

        // Mail clients often declare a CSV as text/plain. Judge such a file by its extension;
        // FileSystem::putAsContent() still checks the content against that extension.
        if ($contentType === 'text/plain' && $filename) {
            $contentType = wp_check_filetype($filename, FileSystem::ticketMimeTypes())['type'] ?: $contentType;
        }

        if ($acceptedMimes && !in_array($contentType, $acceptedMimes)) {
            return new \WP_Error(
                'email_attachment_mime_rejected',
                __('The attachment type is not allowed.', 'fluent-support'),
                ['stage' => 'validation']
            );
        }

        return wp_remote_retrieve_body($response);
    }

    /**
     * Report a failed email attachment without changing the caller's array|null contract.
     *
     * @param \WP_Error $error
     * @param array $file
     * @param int|null $ticketId
     * @return void
     */
    private function reportEmailAttachmentFailure($error, $file, $ticketId = null)
    {
        $errorData = $error->get_error_data();
        $context = [
            'ticket_id' => $ticketId ? absint($ticketId) : null,
            'filename'  => sanitize_file_name((string) Arr::get($file, 'filename', '')),
            'stage'     => is_array($errorData) ? Arr::get($errorData, 'stage', '') : '',
        ];

        /**
         * Fires when an attachment from an incoming email cannot be fetched or stored.
         *
         * @param \WP_Error $error Failure code, message and stage.
         * @param array $context Sanitized filename, ticket ID and failure stage.
         */
        do_action('fluent_support/email_attachment_failed', $error, $context);
    }


    public static function isLocalUploadDisable()
    {
        return Meta::where('key', 'disable_local_upload')
            ->where('object_type', 'enabled_upload_drivers')
            ->exists();
    }

    public static function isIntegratedDriversEnable()
    {
        return Meta::where('key', '!=', 'disable_local_upload')
            ->where('object_type', 'enabled_upload_drivers')
            ->exists();
    }


    public static function __callStatic($method, $params)
    {
        $instance = new static;

        return call_user_func_array([$instance, $method], $params);
    }

    public function __call($method, $params)
    {
        $hiddenMethod = "_" . $method;

        $method = method_exists($this, $hiddenMethod) ? $hiddenMethod : $method;

        return call_user_func_array([$this, $method], $params);
    }
}
