<?php

declare(strict_types=1);

namespace App\Model\BugReport;

use App\Model\BugReport\Entity\TechnicalErrorReport;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Nette\Utils\Json;
use Nette\Utils\JsonException;
use RuntimeException;

use function array_filter;
use function array_map;
use function array_values;
use function htmlspecialchars;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_replace;
use function trim;

/**
 * Creates tasks in Vikunja through its API v1.
 *
 * @see https://vikunja.io/docs/api-documentation/
 */
final class VikunjaTaskService
{
    private ?string $url;

    private ?string $token;

    private int $projectId;

    /** @var list<int> */
    private array $labelIds;

    /**
     * @param array{url?: string|null, token?: string|null, projectId?: string|null, labelIds?: list<string>} $config
     */
    public function __construct(
        private Client $client,
        array $config,
    ) {
        $this->url = $this->normalizeNullableString(rtrim($config['url'] ?? '', '/ '));
        $this->token = $this->normalizeNullableString($config['token'] ?? null);
        $this->projectId = (int) ($config['projectId'] ?? 0);
        $this->labelIds = array_values(array_filter(
            array_map('intval', $config['labelIds'] ?? []),
            static fn (int $labelId): bool => $labelId > 0,
        ));
    }

    public function isConfigured(): bool
    {
        return $this->url !== null
            && $this->token !== null
            && $this->projectId > 0;
    }

    public function createTask(TechnicalErrorReport $report): VikunjaTask
    {
        $data = $this->create(sprintf('/projects/%d/tasks', $this->projectId), [
            'title' => 'Hlášení technické chyby ze Skautského hospodaření',
            'description' => $this->createTaskDescription($report),
        ]);
        $id = $this->getId($data);
        $identifier = $data['identifier'] ?? null;

        return new VikunjaTask(
            $id,
            is_string($identifier) && $identifier !== '' ? $identifier : '#'.$id,
            $this->getTaskUrl($id),
        );
    }

    /** Vikunja ignores labels sent with a new task, each one needs its own request. */
    public function addLabels(VikunjaTask $task): void
    {
        foreach ($this->labelIds as $labelId) {
            $this->create(sprintf('/tasks/%d/labels', $task->id), ['label_id' => $labelId]);
        }
    }

    /** @return string URL of the new comment */
    public function addReplyComment(TechnicalErrorReport $report, string $message): string
    {
        $taskId = $report->getVikunjaTaskId();
        if ($taskId === null) {
            throw new RuntimeException('Technical error report has no Vikunja task.');
        }

        $data = $this->create(sprintf('/tasks/%d/comments', $taskId), [
            'comment' => $this->createReplyComment($message),
        ]);

        return sprintf('%s#comment-%d', $this->getTaskUrl($taskId), $this->getId($data));
    }

    /**
     * Vikunja creates everything with PUT.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function create(string $path, array $payload): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Vikunja integration is not configured.');
        }

        try {
            $response = $this->client->request('PUT', $this->url.'/api/v1'.$path, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer '.$this->token,
                    'User-Agent' => 'skautske-hospodareni',
                ],
                'json' => $payload,
            ]);

            $data = Json::decode((string) $response->getBody(), forceArrays: true);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Vikunja API request failed: '.$e->getMessage(), previous: $e);
        } catch (JsonException $e) {
            throw new RuntimeException('Vikunja API response could not be processed: '.$e->getMessage(), previous: $e);
        }

        if (! is_array($data)) {
            throw new RuntimeException('Vikunja returned an invalid JSON response.');
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function getId(array $data): int
    {
        $id = $data['id'] ?? null;
        if (! is_int($id) || $id <= 0) {
            throw new RuntimeException('Vikunja returned a response without an ID.');
        }

        return $id;
    }

    private function getTaskUrl(int $taskId): string
    {
        return sprintf('%s/tasks/%d', $this->url, $taskId);
    }

    /** Vikunja stores descriptions and comments as HTML, so everything from the report has to be escaped. */
    private function createTaskDescription(TechnicalErrorReport $report): string
    {
        return implode('', [
            '<p>Automatický úkol ze Skautského hospodaření.</p>',
            '<h2>Hlášení</h2>',
            '<ul>',
            '<li><p>Nahlášeno: '.$report->getCreatedAt()->format('Y-m-d H:i:s P').'</p></li>',
            '<li><p>Uživatel: '.$this->escape($report->getReporterDisplayName()).' (ID '.$report->getReporterUserId().')</p></li>',
            '<li><p>URL chyby: '.$this->createReportedUrl($report->getReportedUrl()).'</p></li>',
            '<li><p>Release: '.$this->escape($report->getAppRelease()).'</p></li>',
            '</ul>',
            '<h2>Popis</h2>',
            '<p>'.str_replace(["\r\n", "\n", "\r"], '<br>', $this->escape($report->getDescription())).'</p>',
        ]);
    }

    private function createReportedUrl(?string $url): string
    {
        if ($url === null) {
            return '-';
        }

        $escapedUrl = $this->escape($url);

        return preg_match('~^https?://~i', $url) === 1
            ? sprintf('<a href="%s">%s</a>', $escapedUrl, $escapedUrl)
            : $escapedUrl;
    }

    private function createReplyComment(string $message): string
    {
        return '<p>Admin odeslal uživateli odpověď ze systému.</p>'
            .'<pre><code>'.$this->escape($message).'</code></pre>';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function normalizeNullableString(?string $value): ?string
    {
        $value = trim($value ?? '');

        return $value === '' ? null : $value;
    }
}
