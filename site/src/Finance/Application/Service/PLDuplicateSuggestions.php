<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Entity\PLCategory;

final readonly class PLDuplicateSuggestions
{
    public function __construct(private PLAssistantTasks $tasks, private PLCategoryTreeExporter $exporter)
    {
    }

    /**
     * @param list<PLCategory> $tree
     * @param array<string,string> $paths
     *
     * @return array<string,mixed>
     */
    public function fetch(string $companyId, string $userId, array $tree, array $paths, bool $start): array
    {
        $rows = [];
        foreach (array_slice($tree, 0, 150) as $row) {
            $path = $paths[(string) $row->getId()];
            if (mb_strlen($path) > 512) {
                break;
            }
            $rows[] = ['kind' => $row->getType()->value, 'path' => $path];
        }
        $coverage = ['checked' => count($rows), 'total' => count($tree)];
        if (count($rows) < 2) {
            return $coverage + ['state' => 'insufficient'];
        }
        $revision = hash('sha256', serialize($this->exporter->fromEntities($tree)));
        $answer = $this->tasks->lookup($companyId, $userId, PLAssistantTasks::DUPLICATES, $revision, ['rows' => $rows], $start);
        if ('ready' !== $answer['state']) {
            return $coverage + ['state' => $answer['state']];
        }
        $pairs = $answer['output']['pairs'] ?? null;
        $failure = $coverage + ['state' => 'failed'];
        if (!is_array($pairs) || !array_is_list($pairs) || count($pairs) > 12) {
            return $failure;
        }
        $issues = $seen = [];
        foreach ($pairs as $pair) {
            $a = $pair['a'] ?? null;
            $b = $pair['b'] ?? null;
            $why = $pair['reason'] ?? null;
            if (!is_int($a) || !is_int($b) || $a === $b || !isset($rows[$a],$rows[$b]) || $rows[$a]['kind'] !== $rows[$b]['kind'] || !is_string($why) || '' === trim($why) || mb_strlen($why) > 200 || isset($seen[$a][$b])) {
                return $failure;
            }
            $seen[$a][$b] = $seen[$b][$a] = true;
            $issues[] = ['kind' => 'ai', 'source' => 'ai', 'severity' => 'review', 'ids' => [$tree[$a]->getId(), $tree[$b]->getId()], 'message' => $why];
        }

        return $coverage + ['state' => 'ready', 'issues' => $issues];
    }
}
