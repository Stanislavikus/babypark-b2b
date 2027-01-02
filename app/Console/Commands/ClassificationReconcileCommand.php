<?php

namespace App\Console\Commands;

use App\Models\ClassificationReceiver;
use App\Services\Classification\ClassificationReconciler;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** The closed comparison by hand of the test stage: files in, a result out, nothing is sent. */
final class ClassificationReconcileCommand extends Command
{
    private const array COLUMNS = ['link_id', 'template_id', 'assignment_version'];

    protected $signature = 'classification:reconcile {receiver : Id of the receiver}
        {--held= : CSV of what the receiver holds: link_id, template_id, assignment_version, category_id}
        {--held-tree=0 : Version of the tree the receiver holds}
        {--agreed= : CSV of agreed pairs kept apart: link_id, template_id, assignment_version}
        {--ours : Only print our own list as CSV}';

    protected $description = 'Compare the categories of products here, at the receiver and in the list of agreed pairs.';

    public function handle(ClassificationReconciler $reconciler): int
    {
        $receiver = ClassificationReceiver::withoutWorkspaceScope()->findOrFail($this->argument('receiver'));
        if ($this->option('ours')) {
            $this->line(implode(',', [...self::COLUMNS, 'category_id']));
            foreach ($reconciler->ours($receiver) as $row) {
                $this->line(implode(',', $row));
            }

            return self::SUCCESS;
        }
        try {
            $result = $reconciler->compare($receiver, $this->rows('held', [...self::COLUMNS, 'category_id']), (int) $this->option('held-tree'), $this->rows('agreed', self::COLUMNS));
        } catch (InvalidArgumentException $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }
        $this->info($result->is_matched ? "Equal: {$result->links} pairs, tree {$result->tree_version}." : count($result->differences).' differences.');
        $this->table(['kind', 'link', 'card', 'ours', 'theirs'], array_map(static fn (array $row): array => [$row['kind'], $row['link_id'] ?? '', $row['template_id'] ?? '', $row['ours'] ?? '', $row['theirs'] ?? ''], $result->differences));

        return $result->is_matched ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<string>  $columns
     * @return list<array<string, string>>
     */
    private function rows(string $option, array $columns): array
    {
        $file = is_string($this->option($option)) ? @fopen($this->option($option), 'r') : false;
        if ($file === false) {
            throw new InvalidArgumentException("The file of --{$option} cannot be read.");
        }
        $head = fgetcsv($file, escape: '') ?: [];
        if (array_diff($columns, $head) !== []) {
            throw new InvalidArgumentException("--{$option} needs the columns ".implode(', ', $columns).'.');
        }
        $rows = [];
        while (($row = fgetcsv($file, escape: '')) !== false) {
            if (count($row) !== count($head)) {
                throw new InvalidArgumentException("A row of --{$option} is broken.");
            }
            $rows[] = array_combine($head, $row);
        }
        fclose($file);

        return $rows;
    }
}
