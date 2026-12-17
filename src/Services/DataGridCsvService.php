<?php
namespace TypeRocket\Services;

use TypeRocket\Http\DataGridCsvDownload;

/**
 * Registers the authenticated Data Grid CSV download and revision preview handler.
 */
class DataGridCsvService extends Service
{
    /**
     * Register the authenticated CSV download handler when the service is loaded.
     *
     * TypeRocket resolves the constructor at boot, so WordPress can dispatch the
     * action even when the request never fetches the service from the container.
     *
     * @param DataGridCsvDownload $download Handler for downloads and revision previews.
     */
    public function __construct(DataGridCsvDownload $download)
    {
        $download->register();
    }
}
