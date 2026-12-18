<?php
namespace TypeRocket\Services;

class WordPressMailDriver implements MailDriver
{
    /**
     * @param string|array $to
     * @param string $subject
     * @param string $message
     * @param string|array $headers
     * @param array $attachments
     *
     * Watch this thread for updates to wp_mail
     *
     * @link https://github.com/WordPress/WordPress/commits/master/wp-includes/pluggable.php
     *
     * @return bool
     */
    public function send( $to, $subject, $message, $headers = '', $attachments = [] ) : bool
    {
        $removed = remove_filter('pre_wp_mail', 'typerocket_mail_service_override_wp_mail', 0);

        try {
            return \wp_mail(...func_get_args());
        } finally {
            // Restore the override only when it was active before this call.
            if($removed) {
                add_filter('pre_wp_mail', 'typerocket_mail_service_override_wp_mail', 0, 2);
            }
        }
    }

    public function sendWithFilteredWpMailArguments($to, $subject, $message, $headers, $attachments) : ?bool
    {
        // Let wp_mail() continue with its original arguments, including embeds.
        return null;
    }
}
