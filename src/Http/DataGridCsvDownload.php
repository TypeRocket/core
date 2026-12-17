<?php
namespace TypeRocket\Http;

use TypeRocket\Core\Resolver;
use TypeRocket\Exceptions\ModelException;
use TypeRocket\Utility\DataGridCsv;

/**
 * Serve private CSV attachments and revision previews to authorized editors.
 *
 * A registered WordPress context or the CSV service enables this endpoint.
 * The signed grant identifies the grid and the registered context checks access.
 */
class DataGridCsvDownload
{
    /** @var string WordPress admin-post action used by the CSV editor. */
    public const ACTION = 'typerocket_data_grid_csv';

    /**
     * Register the authenticated WordPress action and resolve its HTTP dependencies.
     *
     * @return void
     */
    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, function () {
            (new Resolver)->resolveCallable([$this, 'respond'], [Response::getFromContainer()]);
        });
    }

    /**
     * Build a URL for the current CSV or a saved revision.
     *
     * @param string $grant Signed read grant issued for the grid.
     * @param string|null $revision Saved revision identifier. Null selects the current file.
     * @param bool $preview True returns parsed grid JSON. False returns a CSV attachment.
     * @return string The admin-post URL to use in the editor.
     */
    public static function url(string $grant, ?string $revision = null, bool $preview = false): string
    {
        $query = ['action' => self::ACTION, 'grid' => $grant];
        if ($revision !== null) {
            $query['revision'] = $revision;
        }
        if ($preview) {
            $query['preview'] = '1';
        }

        return add_query_arg($query, admin_url('admin-post.php'));
    }

    /**
     * Verify the grant and return a non-cacheable CSV attachment or bare grid JSON.
     *
     * Invalid query arguments produce a 400, denied access a 403, and an
     * unavailable file or revision a 404.
     *
     * @param Request $request The request carrying the grant, revision, and preview flag.
     * @param Response $response The container response used to send headers and the body.
     * @return void
     */
    public function respond(Request $request, Response $response): void
    {
        $response->disablePageCache()->setHeader('X-Content-Type-Options', 'nosniff');
        if (!is_user_logged_in()) {
            $response->forbidden(esc_html__('Sign in to access this CSV file.', 'typerocket-domain'))->exitAny();
            return;
        }

        $grant = $request->getDataGet('grid', '');
        $revision = $request->getDataGet('revision');
        if (!is_string($grant) || ($revision !== null && !is_string($revision))) {
            $response->bad(esc_html__('Invalid CSV request.', 'typerocket-domain'))->exitAny();
            return;
        }

        try {
            $reference = DataGridCsv::openRead($grant);
        } catch (ModelException|\RuntimeException) {
            $response->forbidden(esc_html__('You cannot access this CSV file.', 'typerocket-domain'))->exitAny();
            return;
        }

        try {
            $store = DataGridCsv::store($reference['revisions'], $reference['rows'] ?? null, $reference['columns'] ?? null);
            $file = $reference['file'];
            $body = $request->getDataGet('preview') === '1'
                ? $store->load($file, $revision)['grid']
                : $this->download($store->path($file, $revision), $file);
        } catch (ModelException|\RuntimeException) {
            $response->error(esc_html__('The CSV file is unavailable.', 'typerocket-domain'), 404)->exitAny();
            return;
        }

        $response->setStatus(200)->setReturn($body)->finish();
    }

    /**
     * Open a verified CSV and prepare its response body for streaming.
     *
     * The callback sends the attachment headers and closes the open handle
     * after writing the file bytes.
     *
     * @param string $path Absolute file path verified by the private CSV store.
     * @param string $file Server-generated filename to advertise for the download.
     * @return \Closure(Response): void Callback consumed by Response::finish().
     * @throws \RuntimeException If the file cannot be opened for reading.
     */
    protected function download(string $path, string $file): \Closure
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open the CSV for download.');
        }

        return static function (Response $response) use ($file, $stream): void {
            try {
                // The store has validated the filename, and CSV has a known media type.
                $response->setHeaders([
                    'Content-Type' => 'text/csv; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="' . $file . '"',
                ]);
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        };
    }
}
