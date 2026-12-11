<?php

namespace FluentSupport\App\Services;

use Exception;
use FluentSupport\App\Models\Agent;
use FluentSupport\App\Models\Customer;
use FluentSupport\App\Services\Includes\FileSystem;

class AvatarUploder
{
    /**
     * @param array $file
     * @param int $userid Person id
     * @param string $type 'customer' or 'agent'
     * @throws Exception
     * @return array
     */
    public function addOrUpdateProfileImage ( $file, $userid, $type )
    {
        $this->validateExtension($file);

        $user = $type == 'customer'? Customer::findOrFail($userid) : Agent::findOrFail($userid);

        $uploadedImage = FileSystem::setSubDir(strtolower($type).'_avatars')->put($file);


        if ( !$uploadedImage || !empty($uploadedImage[0]['error']) || empty($uploadedImage[0]['url']) ) {
            throw new Exception(esc_html__('Something went wrong while updating the profile picture', 'fluent-support'), 403);
        }

        $user->avatar = $uploadedImage[0]['url'];
        $user->save();

        return [
            'message' => __('Profile picture has been updated successfully', 'fluent-support'),
            'image'   => $user->avatar,
            $type     => $user
        ];
    }

    /**
     * @param array $file
     * @throws Exception
     * @return bool
     */
    private function validateExtension($file)
    {
        /**
         * Filter allowed profile picture extensions.
         * @param array $allowedExtension
         */
        $allowedExtension = apply_filters('fluent_support/allowed_customer_profile_picture_file_type',
        array('jpeg', 'jpe', 'jpg', 'png'));

        $ext = $file['file']->getClientOriginalExtension();

        if( !in_array($ext, $allowedExtension) ) {
            throw new Exception(
                sprintf(
                    // translators: %s is a comma-separated list of allowed file extensions (e.g., "jpg, png, gif")
                    esc_html__('Unsupported file submitted, allowed image file types are: %s', 'fluent-support'),
                    esc_html(implode(", ", $allowedExtension))
                ), 403
            );
        }

        return true;
    }
}
