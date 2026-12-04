<?php

namespace KocherReisen\Plugin\Task\Bikepackingcheck\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\SubscriberInterface;

final class Bikepackingcheck extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    protected const TASKS_MAP = [
        'bikepackingcheck.feed' => [
            'langConstPrefix' => 'PLG_TASK_BIKEPACKINGCHECK_TASK',
            'method' => 'createDigests',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList' => 'advertiseRoutines',
            'onExecuteTask' => 'standardRoutineHandler',
        ];
    }

    private function createDigests(ExecuteTaskEvent $event): int
    {
        try {
            $sources = $this->getSources();
            $now = new \DateTimeImmutable(
                'now',
                new \DateTimeZone('Europe/Zurich')
            );
            $today = $now->format('Y-m-d');
            $groups = [];

            foreach ($sources as $source) {
                $this->assertCategory((int) $source['catid']);

                foreach ($this->readSource($source, $now) as $item) {
                    $groups[(int) $source['catid']][] = $item;
                }
            }

            foreach ($groups as $catid => $items) {
                $alias = 'rss-sammelbeitrag-' . $today . '-' . $catid;

                if ($this->articleAliasExists($catid, $alias)) {
                    continue;
                }

                $unique = [];

                foreach ($items as $item) {
                    $unique[$item['url']] = $item;
                }

                $newItems = [];

                foreach ($unique as $item) {
                    if (!$this->wasPreviouslyUsed($catid, $item['url'])) {
                        $newItems[] = $item;
                    }
                }

                if (!$newItems) {
                    continue;
                }

                usort(
                    $newItems,
                    static fn (array $a, array $b): int =>
                        $b['timestamp'] <=> $a['timestamp']
                );

                $this->saveDraft($catid, $alias, $today, $newItems);
            }

            return Status::OK;
        } catch (\Throwable $error) {
            throw new \RuntimeException(
                'RSS-Sammelbeitrag: ' . $error->getMessage(),
                0,
                $error
            );
        }
    }

    private function getSources(): array
    {
        $raw = trim((string) $this->params->get('sources_json', ''));

        if ($raw === '') {
            return [[
                'name' => 'BIKEPACKING.com',
                'url' => 'https://bikepacking.com/feed/',
                'category' => 'Dispatch',
                'catid' => 54,
            ]];
        }

        $sources = json_decode($raw, true);

        if (!is_array($sources) || !array_is_list($sources)) {
            throw new \RuntimeException(
                'Quellen-Konfiguration muss ein JSON-Array sein.'
            );
        }

        foreach ($sources as $source) {
            if (
                !is_array($source)
                || empty($source['name'])
                || empty($source['url'])
                || empty($source['category'])
                || (int) ($source['catid'] ?? 0) < 1
            ) {
                throw new \RuntimeException(
                    'Eine Quelle benötigt name, url, category und catid.'
                );
            }

            if (
                filter_var($source['url'], FILTER_VALIDATE_URL) === false
                || parse_url($source['url'], PHP_URL_SCHEME) !== 'https'
            ) {
                throw new \RuntimeException(
                    'RSS-Quellen müssen gültige HTTPS-Adressen sein.'
                );
            }
        }

        return $sources;
    }

    private function assertCategory(int $catid): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('id') . ' = ' . $catid)
            ->where(
                $db->quoteName('extension')
                . ' = ' . $db->quote('com_content')
            )
            ->where($db->quoteName('published') . ' = 1');

        $db->setQuery($query);

        if (!$db->loadResult()) {
            throw new \RuntimeException(
                'Beitragskategorie ' . $catid
                . ' fehlt oder ist nicht veröffentlicht.'
            );
        }
    }

    private function readSource(
        array $source,
        \DateTimeImmutable $now
    ): array {
        $response = HttpFactory::getHttp()->get(
            $source['url'],
            [],
            15
        );

        if ((int) $response->code !== 200) {
            throw new \RuntimeException(
                $source['name'] . ': HTTP ' . $response->code
            );
        }

        if (strlen($response->body) > 2000000) {
            throw new \RuntimeException(
                $source['name'] . ': Feed ist zu gross.'
            );
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string(
                $response->body,
                'SimpleXMLElement',
                LIBXML_NONET | LIBXML_NOCDATA
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false || !isset($xml->channel->item)) {
            throw new \RuntimeException(
                $source['name'] . ': kein lesbarer RSS-Feed.'
            );
        }

        $results = [];
        $nowTimestamp = $now->getTimestamp();

        foreach ($xml->channel->item as $entry) {
            $matchesCategory = false;

            foreach ($entry->category as $category) {
                if (
                    strcasecmp(
                        trim((string) $category),
                        trim((string) $source['category'])
                    ) === 0
                ) {
                    $matchesCategory = true;
                    break;
                }
            }

            if (!$matchesCategory) {
                continue;
            }

            $url = trim((string) $entry->link);
            $title = trim(
                html_entity_decode(
                    (string) $entry->title,
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                )
            );

            if (
                $title === ''
                || filter_var($url, FILTER_VALIDATE_URL) === false
                || parse_url($url, PHP_URL_SCHEME) !== 'https'
            ) {
                continue;
            }

            $feedHost = strtolower(
                (string) parse_url($source['url'], PHP_URL_HOST)
            );
            $articleHost = strtolower(
                (string) parse_url($url, PHP_URL_HOST)
            );

            if ($articleHost !== $feedHost) {
                continue;
            }

            try {
                $published = new \DateTimeImmutable(
                    trim((string) $entry->pubDate)
                );
            } catch (\Throwable) {
                continue;
            }

            $timestamp = $published->getTimestamp();

            if (
                $timestamp > $nowTimestamp
                || $timestamp < $nowTimestamp - 48 * 3600
            ) {
                continue;
            }

            $results[] = [
                'source' => (string) $source['name'],
                'title' => $title,
                'url' => $url,
                'timestamp' => $timestamp,
                'excerpt' => $this->extractExcerpt(
                    (string) $entry->description
                ),
            ];
        }

        return $results;
    }

    private function extractExcerpt(string $description): string
    {
        if (
            preg_match(
                '~<p\b[^>]*>(.*?)</p>~is',
                $description,
                $matches
            ) !== 1
        ) {
            return '';
        }

        $text = html_entity_decode(
            strip_tags($matches[1]),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );

        $text = preg_replace('/\s+/u', ' ', trim($text));

        if (!is_string($text) || $text === '') {
            return '';
        }

        if (mb_strlen($text, 'UTF-8') > 220) {
            $text = rtrim(mb_substr($text, 0, 220, 'UTF-8'))
                . ' …';
        }

        return $text;
    }

    private function articleAliasExists(int $catid, string $alias): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('catid') . ' = ' . $catid)
            ->where(
                $db->quoteName('alias')
                . ' = ' . $db->quote($alias)
            )
            ->where($db->quoteName('state') . ' >= 0');

        $db->setQuery($query);

        return (bool) $db->loadResult();
    }

    private function wasPreviouslyUsed(int $catid, string $url): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select($db->quoteName('introtext'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('catid') . ' = ' . $catid)
            ->where(
                $db->quoteName('alias')
                . ' LIKE ' . $db->quote('rss-sammelbeitrag-%')
            )
            ->where(
                $db->quoteName('created')
                . ' >= ' . $db->quote(
                    gmdate('Y-m-d H:i:s', time() - 14 * 86400)
                )
            );

        $db->setQuery($query);

        foreach ((array) $db->loadColumn() as $text) {
            if (str_contains((string) $text, $url)) {
                return true;
            }
        }

        return false;
    }

    private function saveDraft(
        int $catid,
        string $alias,
        string $today,
        array $items
    ): void {
        $html = '<p>Neue Meldungen aus ausgewählten RSS-Quellen. '
            . 'Bitte Auszüge und Quellen vor der Veröffentlichung prüfen.'
            . '</p><ul>';

        foreach ($items as $item) {
            $title = htmlspecialchars(
                $item['title'],
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
            $source = htmlspecialchars(
                $item['source'],
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
            $url = htmlspecialchars(
                $item['url'],
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
            $date = gmdate('d.m.Y', $item['timestamp']);

            // Ein eigener Block je Meldung, mit Abstand zur nächsten.
            $html .= '<li style="margin-bottom: 1.5em;">'
                . '<strong>' . $title . '</strong>'
                . ' (' . $date . ')';

            if ($item['excerpt'] !== '') {
                $excerpt = htmlspecialchars(
                    $item['excerpt'],
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                );

                $html .= '<p>Auszug aus der Quelle: '
                    . $excerpt . '</p>';
            }

            // Quelle steht immer unterhalb des Auszugs bzw. Titels.
            $html .= '<p>Quelle: <a href="' . $url . '"'
                . ' target="_blank" rel="noopener noreferrer">'
                . $source . ' – Originalmeldung</a></p></li>';
        }

        $html .= '</ul>';

        $dateForTitle = new \DateTimeImmutable(
            $today,
            new \DateTimeZone('Europe/Zurich')
        );

        $model = Factory::getApplication()
            ->bootComponent('com_content')
            ->getMVCFactory()
            ->createModel(
                'Article',
                'Administrator',
                ['ignore_request' => true]
            );

        if ($model === null) {
            throw new \RuntimeException(
                'Das Joomla-Artikelmodell konnte nicht geladen werden.'
            );
        }

        $data = [
            'id' => 0,
            'title' => 'Bikepacking-News vom '
                . $dateForTitle->format('d.m.Y'),
            'alias' => $alias,
            'catid' => $catid,
            'state' => 0,
            'featured' => 0,
            'access' => 1,
            'language' => '*',
            'created_by' => 14,
            'introtext' => $html,
            'fulltext' => '',
            'articletext' => $html,
        ];

        if (!$model->save($data)) {
            throw new \RuntimeException(
                'Joomla konnte den Entwurf nicht speichern: '
                . (string) $model->getError()
            );
        }
    }
}
