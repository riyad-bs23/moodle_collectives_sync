<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use Psr\Log\LoggerInterface;

/**
 * Turns seeds/<template>/NN-Title.md into a flat page tree under the landing page.
 *
 * `blank` deliberately seeds nothing: Collectives already creates a landing page,
 * and a second empty page would just be noise.
 */
class TemplateSeeder {
    public function __construct(
        private ICollectiveClient $client,
        private LoggerInterface $logger,
        private string $seedsDir,
    ) {
    }

    /**
     * $collectiveName and $template are unrelated and both required: the former is
     * the sanitised name WebDAV paths are keyed on, the latter selects a
     * seeds/<template>/ directory. Neither may default to the other — doing so
     * would make a short call write pages into `.Collectives/<template>/`, the
     * wrong folder, and it would only look correct against a mocked client.
     */
    public function seed(int $collectiveId, string $collectiveName, string $template): int {
        if ($template === 'blank') {
            return 0;
        }
        $dir = $this->seedsDir . '/' . basename($template);
        if (!is_dir($dir)) {
            $this->logger->warning('[moodle_collectives_sync] unknown template', ['template' => $template]);
            return 0;
        }

        $files = glob($dir . '/*.md') ?: [];
        sort($files, SORT_STRING);   // numeric prefixes give the intended order

        // Existing titles first, so a retry converges instead of duplicating.
        // Collectives does NOT dedupe: asking three times for "Roles" produced
        // "Roles", "Roles (2)", "Roles (3)" — verified live on 4.4.2. Seeding runs
        // again on every retried ensure event, so without this the tree grows.
        $existing = [];
        $landingId = 0;
        foreach ($this->client->listPages($collectiveId) as $page) {
            $existing[$page['title']] = true;
            if ($landingId === 0 && $page['parentId'] === 0) {
                $landingId = $page['id'];
            }
        }
        if ($landingId === 0) {
            $this->logger->warning('[moodle_collectives_sync] no landing page; cannot seed', [
                'collective_id' => $collectiveId,
            ]);
            return 0;
        }

        $created = 0;
        foreach ($files as $file) {
            $title = $this->titleFor($file);
            if ($title === 'Readme') {
                // Collectives' own landing page is already called Readme; writing a
                // second one would produce "Readme (2)".
                continue;
            }
            if (isset($existing[$title])) {
                continue;   // seeded by an earlier attempt
            }
            // parentId = the LANDING PAGE, never 0. parentId=0 answers 404 and yet
            // still creates the page (verified live), so a client that retried on
            // 404 would duplicate silently.
            // Read BEFORE creating, and fail loudly. file_get_contents() returns
            // false (a warning, not an exception) for an unreadable file, which
            // (string) would coerce to '' — creating an empty page and counting it as
            // created. That is a real failure reported as success, the failure class
            // this project keeps tripping over.
            // @-suppressed: we handle the false case explicitly below, so the raw
            // PHP-level warning would just be noise on top of our own error path.
            $markdown = @file_get_contents($file);
            if ($markdown === false) {
                throw new \RuntimeException('unreadable seed file: ' . $file);
            }
            $this->client->createPage($collectiveId, $landingId, $title);
            // Content goes over WebDAV, addressed by NAME + TITLE (not ids).
            $this->client->writePage($collectiveName, $title, $markdown);
            $created++;
        }
        return $created;
    }

    private function titleFor(string $path): string {
        $name = basename($path, '.md');
        $name = preg_replace('/^\d+-/', '', $name) ?? $name;
        return str_replace('-', ' ', $name);
    }
}
