<?php

namespace Securetxt;

// =====================================================================
//  Écran de démarrage : création du coffre ou mot de passe
// =====================================================================
final class UnlockView implements View
{
    private const LOGO = [
        '█▀▀ █▀▀ █▀▀ █ █ █▀█ █▀▀ ▀█▀ █ █ ▀█▀',
        '▀▀█ █▀▀ █   █ █ █▀▄ █▀▀  █   █   █ ',
        '▀▀▀ ▀▀▀ ▀▀▀ ▀▀▀ ▀ ▀ ▀▀▀  ▀  ▀ ▀  ▀ ',
    ];

    private string $pw = '';
    private string $first = '';
    private int $stage;          // 0 = déverrouiller, 1 = nouveau mot de passe, 2 = confirmation
    private string $msg;
    private bool $err = false;

    public function __construct(private App $app)
    {
        $this->stage = $app->vault->exists() ? 0 : 1;
        $this->msg = $this->stage === 0
            ? 'Entre ton mot de passe.'
            : 'Nouveau coffre : choisis un mot de passe (6 car. min).';
    }

    public function rawKeys(): bool { return true; }
    public function perform(string $action): void {}
    public function mouse(string $kind, int $x, int $y, string $mods): void {}

    public function render(int $w, int $h): array
    {
        $c = T::$c;
        $lines = [];
        $logo = $this->app->settings->themeLogo() ?? self::LOGO;
        if (count($logo) > $h - 11) {
            $logo = $h >= 14 ? self::LOGO : [];   // pas la place : logo Securetxt, ou rien
        }
        $logoW = 0;
        foreach ($logo as $l) {
            $logoW = max($logoW, mb_strlen($l));
        }
        foreach ($logo as $l) {
            $lines[] = [$l, $c['logo']];
        }
        if ($logo) {
            $lines[] = ['', null];
        }
        $lines[] = ['SECURETXT  v' . SECURETXT_VERSION . '  - notes chiffrées', $c['dim']];
        $lines[] = ['Coffre : ' . $this->app->vault->dir(), $c['dim']];
        $lines[] = ['', null];
        $lines[] = ['READY', $c['heading']];
        $lines[] = [$this->msg, $this->err ? $c['error'] : null];
        $label = $this->stage === 2 ? 'CONFIRMATION> ' : 'MOT DE PASSE> ';
        $lines[] = [$label . str_repeat('*', mb_strlen($this->pw)), null];

        $x0 = max(2, intdiv($w - max($logoW, 36), 2));
        $y0 = max(1, intdiv($h - 2 - count($lines), 2) + 1);
        $out = [$this->app->header(' SECURETXT', 'v' . SECURETXT_VERSION . ' ')];
        for ($y = 1; $y < $h - 1; $y++) {
            $row = new Row($w, $c['text']);
            $line = $lines[$y - $y0] ?? null;
            if ($line !== null) {
                $row->add(str_repeat(' ', $x0))->add($line[0], $line[1]);
            }
            $out[] = $row->done();
        }
        $out[] = $this->app->footer([['key:ENTER', 'Valider'], ['key:ESC', 'Quitter']]);
        $cursor = [min($w - 1, $x0 + mb_strlen($label) + mb_strlen($this->pw)), $y0 + count($lines) - 1];
        return [$out, $cursor];
    }

    public function handle(string $k): void
    {
        if ($k === 'ESC' || $k === 'C-Q') {
            $this->app->quit();
            return;
        }
        if ($k === 'BACKSPACE') {
            $this->pw = mb_substr($this->pw, 0, -1);
            return;
        }
        if ($k === 'ENTER') {
            $this->submit();
            return;
        }
        if (strncmp($k, 'PASTE:', 6) === 0) {
            $this->pw .= strtok(substr($k, 6), "\n") ?: '';
            return;
        }
        if (mb_strlen($k) === 1) {
            $this->pw .= $k;
        }
    }

    private function submit(): void
    {
        $pw = $this->pw;
        $this->pw = '';
        $this->err = false;
        if ($this->stage === 0) {
            $this->msg = 'Déverrouillage...';
            $this->app->draw();
            $ok = $this->app->vault->unlock($pw);
            sodium_memzero($pw);
            if ($ok) {
                $this->app->onUnlocked();
                return;
            }
            $this->msg = 'Mot de passe incorrect.';
            $this->err = true;
            return;
        }
        if ($this->stage === 1) {
            if (mb_strlen($pw) < 6) {
                $this->msg = 'Au moins 6 caractères, s\'il te plaît.';
                $this->err = true;
                return;
            }
            $this->first = $pw;
            $this->stage = 2;
            $this->msg = 'Retape le même mot de passe.';
            return;
        }
        if ($pw !== $this->first) {
            $this->first = '';
            $this->stage = 1;
            $this->msg = 'Les deux mots de passe sont différents. Recommence.';
            $this->err = true;
            return;
        }
        $this->msg = 'Création du coffre...';
        $this->app->draw();
        $this->app->vault->create($pw);
        sodium_memzero($pw);
        $this->first = '';
        Welcome::seed($this->app->vault);
        $this->app->onUnlocked();
    }
}

// =====================================================================
//  Arborescence : dossiers puis notes, triés par ordre alphabétique
// =====================================================================
final class TreeView implements View
{
    /** @var list<array<string,mixed>> lignes affichées */
    private array $rows = [];
    /** État du coffre lors du dernier calcul (structure + contenu). */
    private string $stamp = '';
    /** @var array<string,bool> dossiers fermés */
    private array $collapsed = [];
    /** @var array<string,bool> branches de notes ouvertes (clé : chaîne d'ids "a>b>c"), fermées par défaut */
    private array $expanded = [];
    /** @var array<string,list<string>> note => notes enfants (ses liens [[...]]) */
    private array $children = [];
    /** @var array<string,list<string>> note => notes parentes */
    private array $parents = [];
    /** @var array<string,array{0:string,1:int,2:list<string>}> liens déjà analysés par note */
    private array $linkCache = [];
    private int $sel = 0;
    private int $top = 0;
    private int $bodyH = 20;
    private bool $follow = true;
    private ?string $want = null;
    /** Au lancement de l'application, tous les dossiers sont fermés. */
    private bool $firstBuild = true;
    /** @var array<string,bool> notes affichées à la racine de leur dossier au dernier calcul (garde l'arborescence stable quand une boucle apparaît) */
    private array $prevRoots = [];

    public function __construct(private App $app)
    {
    }

    public function rawKeys(): bool { return false; }

    /** Verrouillage : on oublie les noms et les liens, on garde seulement l'état des dossiers et branches. */
    public function forget(): void
    {
        $this->rows = [];
        $this->children = $this->parents = $this->linkCache = [];
        $this->stamp = '';
    }

    /** Sélectionne un élément (et déplie ce qu'il faut pour le voir). */
    public function focus(string $type, string $path, bool $open = false): void
    {
        for ($p = Vault::parent($path); $p !== ''; $p = Vault::parent($p)) {
            unset($this->collapsed[$p]);
        }
        if ($open && $type === 'folder') {
            unset($this->collapsed[$path]);
        }
        $this->want = $type . ':' . $path;
        $this->stamp = '';
        $this->follow = true;
    }

    private function currentStamp(): string
    {
        $v = $this->app->vault;
        return $v->version() . ':' . $v->contentVersion();
    }

    private function sync(): void
    {
        if ($this->stamp !== $this->currentStamp()) {
            $cur = $this->rows[$this->sel] ?? null;
            if ($this->want === null && $cur !== null) {
                $this->want = $cur['key'];
            }
            $this->rebuild();
            $this->stamp = $this->currentStamp();
        }
        if ($this->want !== null) {
            $i = $this->findRow($this->want);
            if ($i === null && strncmp($this->want, 'note:', 5) === 0) {
                $this->reveal(substr($this->want, 5));
                $this->rebuild();
                $i = $this->findRow($this->want);
            }
            if ($i !== null) {
                $this->sel = $i;
            }
            $this->want = null;
        }
        $this->sel = max(0, min($this->sel, count($this->rows) - 1));
    }

    private function findRow(string $want): ?int
    {
        foreach ($this->rows as $i => $r) {
            if ($r['key'] === $want || $r['t'] . ':' . $r['path'] === $want) {
                return $i;
            }
        }
        return null;
    }

    /** Ouvre les branches qui mènent à une note rangée sous son parent. */
    private function reveal(string $path): void
    {
        $id = $this->app->vault->findByPath($path);
        if ($id === null) {
            return;
        }
        $chain = $this->chain($id);
        for ($k = 1; $k < count($chain); $k++) {
            $this->expanded[implode('>', array_slice($chain, 0, $k))] = true;
        }
    }

    /**
     * Notes parentes sous lesquelles la note est rangée dans l'arborescence (même dossier),
     * de la plus haute jusqu'à la note elle-même. Ex. [amélioration, exempledeenfant1, enfantdeenfant1].
     * @return list<string> ids
     */
    public function parentChain(string $id): array
    {
        if ($this->stamp !== $this->currentStamp()) {
            $this->rebuild();
            $this->stamp = $this->currentStamp();
        }
        return $this->chain($id);
    }

    /**
     * Chemin tel qu'on le voit dans l'arborescence : dossiers, puis notes parentes, puis la note.
     * Ex. « test2/test1/enfant1/testenfant3 » (test1 et enfant1 sont des notes parentes).
     */
    public function treePath(string $id): string
    {
        $v = $this->app->vault;
        $path = (string) $v->path($id);
        $names = [];
        foreach ($this->parentChain($id) as $n) {
            $names[] = Vault::base((string) $v->path($n));
        }
        $folder = Vault::parent($path);
        return ($folder === '' ? '' : $folder . '/') . implode('/', $names);
    }

    /** @return list<string> */
    private function chain(string $id): array
    {
        $v = $this->app->vault;
        $chain = [$id];
        $seen = [$id => true];
        for ($cur = $id; ; ) {
            if (isset($this->prevRoots[$cur])) {
                break; // note affichée à la racine de son dossier (cas d'une boucle) : on ne remonte pas plus haut
            }
            $folder = Vault::parent((string) $v->path($cur));
            $next = null;
            foreach ($this->sortByName($this->parents[$cur] ?? []) as $p) {
                if (!isset($seen[$p]) && Vault::parent((string) $v->path($p)) === $folder) {
                    $next = $p;
                    break;
                }
            }
            if ($next === null) {
                break;
            }
            array_unshift($chain, $next);
            $seen[$next] = true;
            $cur = $next;
        }
        return $chain;
    }

    /** @param list<string> $ids @return list<string> */
    private function sortByName(array $ids): array
    {
        $v = $this->app->vault;
        usort($ids, fn ($a, $b) => Text::cmp(Vault::base((string) $v->path($a)), Vault::base((string) $v->path($b))));
        return $ids;
    }

    /** Notes vers lesquelles pointe la note $id (ses enfants), sans les images ni les liens vers des notes inexistantes. */
    private function linksOf(string $id, string $path): array
    {
        $v = $this->app->vault;
        $content = $v->read($id);
        $c = $this->linkCache[$id] ?? null;
        if ($c !== null && $c[0] === $content && $c[1] === $v->version()) {
            return $c[2];
        }
        $kids = [];
        if (strpos($content, '[[') !== false && preg_match_all(Vault::LINK_RE, $content, $m)) {
            foreach ($m[1] as $t) {
                if (strncmp(ltrim($t), 'img:', 4) === 0) {
                    continue;
                }
                $k = $this->app->resolve($t, Vault::parent($path));
                if ($k !== null && $k !== $id) {
                    $kids[$k] = true;
                }
            }
        }
        $kids = $this->sortByName(array_map('strval', array_keys($kids)));
        $this->linkCache[$id] = [$content, $v->version(), $kids];
        return $kids;
    }

    private function rebuild(): void
    {
        $v = $this->app->vault;
        $folders = [];
        foreach ($v->explicitFolders() as $f) {
            for ($p = $f; $p !== ''; $p = Vault::parent($p)) {
                $folders[$p] = true;
            }
        }
        $byFolder = [];
        $this->children = $this->parents = [];
        foreach ($v->notes() as $id => $path) {
            $id = (string) $id;
            $par = Vault::parent($path);
            for ($p = $par; $p !== ''; $p = Vault::parent($p)) {
                $folders[$p] = true;
            }
            $byFolder[$par][] = $id;
            $this->children[$id] = $this->linksOf($id, $path);
            foreach ($this->children[$id] as $k) {
                $this->parents[$k][] = $id;
            }
        }
        if ($this->firstBuild) {
            $this->firstBuild = false;
            foreach (array_keys($folders) as $f) {
                $this->collapsed[(string) $f] = true;
            }
        }
        $subBy = [];
        foreach (array_keys($folders) as $f) {
            $f = (string) $f;
            $subBy[Vault::parent($f)][] = $f;
        }
        foreach ($subBy as &$list) {
            usort($list, fn ($a, $b) => Text::cmp(Vault::base($a), Vault::base($b)));
        }
        unset($list);
        $rootsBy = [];
        foreach ($byFolder as $folder => $ids) {
            $rootsBy[(string) $folder] = $this->rootsOf($ids);
        }
        $this->prevRoots = [];
        foreach ($rootsBy as $ids) {
            foreach ($ids as $id) {
                $this->prevRoots[$id] = true;
            }
        }
        $this->rows = [];
        $this->walk('', 0, $subBy, $rootsBy);
    }

    /**
     * Notes affichées directement dans leur dossier : celles qui n'ont pas de parent dans ce même dossier
     * (les autres sont rangées sous leur parent). En cas de boucle, une note de la boucle reste visible.
     * @param list<string> $ids @return list<string>
     */
    private function rootsOf(array $ids): array
    {
        $in = array_flip($ids);
        $roots = [];
        foreach ($ids as $id) {
            $hasParent = false;
            foreach ($this->parents[$id] ?? [] as $p) {
                if (isset($in[$p])) {
                    $hasParent = true;
                    break;
                }
            }
            if (!$hasParent) {
                $roots[] = $id;
            }
        }
        $seen = [];
        $visit = function (string $id) use (&$visit, &$seen, $in): void {
            if (isset($seen[$id])) {
                return;
            }
            $seen[$id] = true;
            foreach ($this->children[$id] ?? [] as $k) {
                if (isset($in[$k])) {
                    $visit($k);
                }
            }
        };
        foreach ($roots as $r) {
            $visit($r);
        }
        // Notes prises dans une boucle (aucune n'est racine) : on en garde une visible. On préfère celle qui était
        // déjà à la racine, puis celle qui a le plus d'enfants dans ce dossier, puis l'ordre alphabétique. Ainsi,
        // si B pointe vers A alors que A était déjà le parent de B, A reste en haut et B est seulement marquée ↺.
        $kidsIn = function (string $id) use ($in): int {
            $n = 0;
            foreach ($this->children[$id] ?? [] as $k) {
                if (isset($in[$k])) {
                    $n++;
                }
            }
            return $n;
        };
        $rest = [];
        foreach ($this->sortByName($ids) as $i => $id) {
            if (!isset($seen[$id])) {
                $rest[] = [isset($this->prevRoots[$id]) ? 0 : 1, -$kidsIn($id), $i, $id];
            }
        }
        sort($rest);
        foreach ($rest as [, , , $id]) {
            if (!isset($seen[$id])) {
                $roots[] = $id;
                $visit($id);
            }
        }
        return $this->sortByName($roots);
    }

    private function walk(string $folder, int $depth, array &$subBy, array &$rootsBy): void
    {
        foreach ($subBy[$folder] ?? [] as $f) {
            $this->rows[] = ['t' => 'folder', 'path' => $f, 'name' => Vault::base($f), 'key' => 'folder:' . $f,
                'x' => 1 + 2 * $depth, 'id' => null];
            if (empty($this->collapsed[$f])) {
                $this->walk($f, $depth + 1, $subBy, $rootsBy);
            }
        }
        foreach ($rootsBy[$folder] ?? [] as $id) {
            $this->emitNote($id, 1 + 2 * $depth, false, $id, [$id => true], false);
        }
    }

    /** Ajoute une note et, si sa branche est ouverte, ses enfants en dessous (|- ...). */
    private function emitNote(string $id, int $x, bool $branch, string $chain, array $ancestors, bool $cycle): void
    {
        $path = (string) $this->app->vault->path($id);
        // Un lien qui remonte vers une note déjà au-dessus dans la branche ferme une boucle : on ne la redessine pas
        // en dessous, la note courante est simplement marquée ↺ (ses autres enfants restent affichés).
        $kids = [];
        foreach ($cycle ? [] : ($this->children[$id] ?? []) as $k) {
            if (isset($ancestors[$k])) {
                $cycle = true;
            } else {
                $kids[] = $k;
            }
        }
        $open = $kids && !empty($this->expanded[$chain]);
        $name = Vault::base($path);
        if ($branch) {
            // enfant rangé dans un autre dossier que la note du dessus : on montre son chemin
            $parentId = substr($chain, 0, -strlen($id) - 1);
            $parentId = ($p = strrpos($parentId, '>')) === false ? $parentId : substr($parentId, $p + 1);
            if (Vault::parent($path) !== Vault::parent((string) $this->app->vault->path($parentId))) {
                $name = $path;
            }
        }
        $mx = $branch ? $x + 3 : $x;
        $this->rows[] = ['t' => 'note', 'id' => $id, 'path' => $path, 'name' => $name, 'key' => 'chain:' . $chain,
            'chain' => $chain, 'x' => $x, 'mx' => $mx, 'branch' => $branch, 'kids' => (bool) $kids, 'open' => $open, 'cycle' => $cycle];
        if (!$open) {
            return;
        }
        $nameCol = $mx + ($branch ? 2 : 4);
        foreach ($kids as $k) {
            $this->emitNote($k, $nameCol + 2, true, $chain . '>' . $k, $ancestors + [$k => true], false);
        }
    }

    public function render(int $w, int $h): array
    {
        $c = T::$c;
        $this->sync();
        $this->bodyH = $h - 2;
        if ($this->follow) {
            if ($this->sel < $this->top) {
                $this->top = $this->sel;
            }
            if ($this->sel >= $this->top + $this->bodyH) {
                $this->top = $this->sel - $this->bodyH + 1;
            }
        }
        $this->top = max(0, min($this->top, count($this->rows) - 1));
        $out = [$this->app->header(' SECURETXT', count($this->app->vault->notes()) . ' notes ')];
        for ($i = 0; $i < $this->bodyH; $i++) {
            $idx = $this->top + $i;
            $r = $this->rows[$idx] ?? null;
            if ($r === null) {
                $row = new Row($w, $c['text']);
                if ($i === 0 && !$this->rows) {
                    $row->add('  Coffre vide. N = nouvelle note, I = importer des fichiers.', $c['dim']);
                }
                $out[] = $row->done();
                continue;
            }
            $selected = $idx === $this->sel;
            $icon = $selected ? null : $c['folderIcon'];
            $row = new Row($w, $selected ? $c['sel'] : $c['text']);
            $row->add(str_repeat(' ', $r['x']));
            if ($r['t'] === 'folder') {
                $row->add(empty($this->collapsed[$r['path']]) ? '[-] ' : '[+] ', $icon);
                $row->add($r['name'] . '/', $selected ? null : $c['folder']);
            } else {
                if ($r['branch']) {
                    $row->add('|- ', $icon);
                }
                if ($r['kids']) {
                    // ► enfants cachés, ▼ enfants affichés (les dossiers gardent [+] / [-])
                    $mark = $r['open'] ? '▼' : '►';
                    $row->add($r['branch'] ? $mark . ' ' : ' ' . $mark . '  ', $selected ? null : $c['kidsIcon']);
                } elseif (!$r['branch']) {
                    $row->add('    ');
                }
                $row->add($r['name'], ($selected || !$r['branch']) ? null : $c['treeChild']);
                if ($r['cycle']) {
                    $row->add(' ↺', $selected ? null : $c['dim']);
                }
            }
            $out[] = $row->done();
        }
        $cur = $this->rows[$this->sel] ?? null;
        $kidsHint = [];
        if ($cur !== null && $cur['t'] === 'note' && $cur['kids']) {
            $kidsHint = [$cur['open'] ? ['tree.collapse', 'Cacher les enfants'] : ['tree.expand', 'Voir les enfants']];
        }
        $out[] = $this->app->footer([
            ['tree.open', 'Ouvrir'], ...$kidsHint, ['tree.newNote', 'Note'], ['tree.newFolder', 'Dossier'],
            ['tree.settings', 'Réglages'], ['app.search', 'Chercher'], ['tree.rename', 'Renommer'],
            ['tree.delete', 'Effacer'], ['tree.import', 'Importer'], ['tree.export', 'Exporter'],
            ['tree.lock', 'Verrou'], ['tree.quit', 'Quitter'],
        ]);
        return [$out, null];
    }

    private function current(): ?array
    {
        return $this->rows[$this->sel] ?? null;
    }

    /** Dossier dans lequel créer : le dossier sélectionné, ou celui de la note sélectionnée. */
    private function currentFolder(): string
    {
        $r = $this->current();
        if ($r === null) {
            return '';
        }
        return $r['t'] === 'folder' ? $r['path'] : Vault::parent($r['path']);
    }

    public function handle(string $k): void
    {
        $this->follow = true;
        $n = count($this->rows);
        $page = max(1, $this->bodyH - 1);
        switch ($k) {
            case 'UP': $this->sel = max(0, $this->sel - 1); return;
            case 'DOWN': $this->sel = min($n - 1, $this->sel + 1); return;
            case 'PGUP': $this->sel = max(0, $this->sel - $page); return;
            case 'PGDN': $this->sel = min($n - 1, $this->sel + $page); return;
            case 'HOME': $this->sel = 0; return;
            case 'END': $this->sel = $n - 1; return;
        }
        if (($a = $this->app->keys->action('tree', $k)) !== null) {
            $this->perform($a);
        }
    }

    public function perform(string $a): void
    {
        $r = $this->current();
        switch ($a) {
            case 'tree.open':
                if ($r === null) {
                    return;
                }
                if ($r['t'] === 'folder') {
                    $this->toggle($r['path'], empty($this->collapsed[$r['path']]));
                } else {
                    $this->app->openNote($r['id']);
                }
                return;
            case 'tree.toggle':
                if ($r === null) {
                    return;
                }
                if ($r['t'] === 'folder') {
                    $this->toggle($r['path'], empty($this->collapsed[$r['path']]));
                } elseif ($r['kids']) {
                    $this->toggleNote($r['chain'], !$r['open']);
                }
                return;
            case 'tree.expand':
                if ($r === null) {
                    return;
                }
                if ($r['t'] === 'folder') {
                    $this->toggle($r['path'], false);
                } elseif ($r['kids']) {
                    $this->toggleNote($r['chain'], true);
                }
                return;
            case 'tree.collapse':
                if ($r === null) {
                    return;
                }
                if ($r['t'] === 'folder' && empty($this->collapsed[$r['path']])) {
                    $this->toggle($r['path'], true);
                } elseif ($r['t'] === 'note' && $r['open']) {
                    $this->toggleNote($r['chain'], false);
                } elseif ($r['t'] === 'note' && $r['branch']) {
                    $this->want = 'chain:' . substr($r['chain'], 0, strrpos($r['chain'], '>'));
                } elseif (Vault::parent($r['path']) !== '') {
                    $this->want = 'folder:' . Vault::parent($r['path']);
                }
                return;
            case 'tree.newNote': $this->newNote(); return;
            case 'tree.newFolder': $this->newFolder(); return;
            case 'tree.rename': $this->rename(); return;
            case 'tree.delete': $this->delete(); return;
            case 'tree.import': $this->import(); return;
            case 'tree.export': $this->export(false); return;
            case 'tree.exportAll': $this->export(true); return;
            case 'tree.search': $this->app->openSearch($this); return;
            case 'tree.settings': $this->app->openSettings($this); return;
            case 'tree.lock': $this->app->lock(); return;
            case 'tree.quit': $this->app->quit(); return;
        }
    }

    public function mouse(string $kind, int $x, int $y, string $mods): void
    {
        if ($kind === 'wheelup' || $kind === 'wheeldown') {
            $this->top = max(0, min(count($this->rows) - 1, $this->top + ($kind === 'wheelup' ? -3 : 3)));
            $this->follow = false;
            return;
        }
        if ($kind !== 'press' || $y < 1 || $y > $this->bodyH) {
            return;
        }
        $idx = $this->top + $y - 1;
        if (!isset($this->rows[$idx])) {
            return;
        }
        $this->sel = $idx;
        $this->follow = true;
        $r = $this->rows[$idx];
        if ($r['t'] === 'folder') {
            if (($x >= $r['x'] && $x < $r['x'] + 3) || $this->app->clicks >= 2) {
                $this->toggle($r['path'], empty($this->collapsed[$r['path']]));
            }
        } elseif ($r['kids'] && $x >= $r['x'] && $x < $r['mx'] + 3) {
            $this->toggleNote($r['chain'], !$r['open']);
        } elseif ($this->app->clicks >= 2) {
            $this->app->openNote($r['id']);
        }
    }

    private function toggle(string $path, bool $collapse): void
    {
        if ($collapse) {
            $this->collapsed[$path] = true;
        } else {
            unset($this->collapsed[$path]);
        }
        $this->want = 'folder:' . $path;
        $this->stamp = '';
    }

    private function toggleNote(string $chain, bool $open): void
    {
        if ($open) {
            $this->expanded[$chain] = true;
        } else {
            unset($this->expanded[$chain]);
        }
        $this->want = 'chain:' . $chain;
        $this->stamp = '';
    }

    private static function join(string $folder, string $name): string
    {
        return Vault::normalize($folder === '' ? $name : $folder . '/' . $name);
    }

    private function newNote(): void
    {
        $folder = $this->currentFolder();
        $this->app->ask('Nouvelle note : ' . ($folder === '' ? '' : $folder . '/'), '', function ($name) use ($folder): void {
            if ($name === null || trim($name) === '') {
                return;
            }
            $path = self::join($folder, $name);
            if (($err = Vault::validate($path)) !== null) {
                $this->app->error($err);
                return;
            }
            $id = $this->app->vault->findByPath($path) ?? $this->app->vault->createNote($path);
            $this->focus('note', $path);
            $this->app->openNote($id);
        });
    }

    private function newFolder(): void
    {
        $folder = $this->currentFolder();
        $this->app->ask('Nouveau dossier : ' . ($folder === '' ? '' : $folder . '/'), '', function ($name) use ($folder): void {
            if ($name === null || trim($name) === '') {
                return;
            }
            $path = self::join($folder, $name);
            if (($err = Vault::validate($path)) !== null) {
                $this->app->error($err);
                return;
            }
            $this->app->vault->createFolder($path);
            $this->focus('folder', $path);
        });
    }

    private function rename(): void
    {
        $r = $this->current();
        if ($r === null) {
            return;
        }
        // une note rangée sous ses parents est proposée avec son chemin d'arborescence
        // (« test2/test1/enfant1/testenfant3 »), mais elle reste dans son vrai dossier (« test2/ »)
        $shown = $r['t'] === 'note' ? $this->treePath($r['id']) : $r['path'];
        $this->app->ask('Renommer en : ', $shown, function ($name) use ($r, $shown): void {
            if ($name === null) {
                return;
            }
            $path = Vault::normalize($name);
            $treePrefix = Vault::parent($shown);
            $realFolder = Vault::parent($r['path']);
            if ($r['t'] === 'note' && $treePrefix !== $realFolder
                && strncmp($path, $treePrefix . '/', strlen($treePrefix) + 1) === 0) {
                // seule la fin a changé : on renomme la note dans son dossier
                $rest = substr($path, strlen($treePrefix) + 1);
                $path = $realFolder === '' ? $rest : $realFolder . '/' . $rest;
            }
            if (($err = Vault::validate($path)) !== null) {
                $this->app->error($err);
                return;
            }
            // une note parente n'est pas un dossier : on refuse de « ranger » dedans
            for ($f = Vault::parent($path); $f !== ''; $f = Vault::parent($f)) {
                if ($this->app->vault->findByPath($f) !== null) {
                    $this->app->error('« ' . $f . ' » est une note, pas un dossier. Pour changer de note parente, modifie ses liens [[...]].');
                    return;
                }
            }
            if ($path === $r['path']) {
                return;
            }
            if ($r['t'] === 'folder') {
                $this->app->vault->renameFolder($r['path'], $path);
            } else {
                $this->app->vault->rename($r['id'], $path);
            }
            $this->focus($r['t'], $path);
            $this->app->info('Renommé. Pense à mettre à jour les liens [[...]] qui utilisaient l\'ancien nom.');
        });
    }

    private function delete(): void
    {
        $r = $this->current();
        if ($r === null) {
            return;
        }
        if ($r['t'] === 'note') {
            $this->app->confirm('Effacer la note « ' . $r['path'] . ' » ?', function () use ($r): void {
                $this->app->vault->deleteNote($r['id']);
                $this->app->info('Note effacée.');
            });
            return;
        }
        $count = count($this->app->vault->notesInFolder($r['path']));
        $this->app->confirm('Effacer le dossier « ' . $r['path'] . ' » et ses ' . $count . ' note(s) ?', function () use ($r): void {
            $this->app->vault->deleteFolder($r['path']);
            $this->app->info('Dossier effacé.');
        });
    }

    private function import(): void
    {
        $folder = $this->currentFolder();
        $dest = $folder === '' ? 'la racine' : $folder . '/';
        $this->app->ask('Importer dans ' . $dest . ' (fichier, dossier ou export .stx) : ', Transfer::homeDir(), function ($src) use ($folder): void {
            if ($src === null || trim($src) === '') {
                return;
            }
            $src = Transfer::cleanPath($src);
            if (Package::isPackage($src)) {
                $this->importPackage($src, $folder);
                return;
            }
            [$n, $skipped, $first] = Transfer::import($this->app->vault, $src, $folder);
            if ($first !== null) {
                $this->focus('note', $first);
            }
            $msg = $n . ' note(s) importée(s)';
            if ($skipped) {
                $msg .= ', ' . $skipped . ' fichier(s) ignoré(s) (pas du texte)';
            }
            $this->app->info($msg . '. Les originaux sont toujours en clair sur le disque : supprime-les si besoin.');
        }, fn (string $v): array => Transfer::complete($v));
    }

    /** Import d'un export chiffré : mot de passe du fichier, puis rechiffrement avec la clé du coffre. */
    private function importPackage(string $file, string $folder): void
    {
        $this->app->askSecret('Mot de passe de « ' . basename($file) . ' » : ', function ($pw) use ($file, $folder): void {
            if ($pw === null || $pw === '') {
                return;
            }
            try {
                $data = Package::open($file, $pw);
            } catch (\RuntimeException $e) {
                $this->app->error($e->getMessage());
                return;
            }
            if (!$data['notes'] && !$data['folders']) {
                $this->app->info('Cet export ne contient aucune note.');
                return;
            }
            [$n, $first] = Package::insert($this->app->vault, $data, $folder);
            if ($first !== null) {
                $this->focus('note', $first);
            }
            $this->app->info($n . ' note(s) importée(s) depuis l\'export chiffré, maintenant protégées par le mot de passe du coffre.');
        });
    }

    private function export(bool $all): void
    {
        $v = $this->app->vault;
        $r = $this->current();
        if ($all) {
            $ids = array_keys($v->notes());
            $base = '';
            $kind = 'vault';
            $sel = '';
            $label = 'tout le coffre';
        } elseif ($r === null) {
            return;
        } elseif ($r['t'] === 'note') {
            $ids = [$r['id']];
            $base = Vault::parent($r['path']);
            $kind = 'note';
            $sel = $r['path'];
            $label = '« ' . $r['path'] . ' »';
        } else {
            $ids = $v->notesInFolder($r['path']);
            $base = Vault::parent($r['path']);
            $kind = 'folder';
            $sel = $r['path'];
            $label = '« ' . $r['path'] . '/ »';
        }
        if (!$ids && $kind !== 'folder') {
            $this->app->info('Rien à exporter.');
            return;
        }
        $this->app->choose('Exporter ' . $label . ' :  C = chiffré (.stx)   T = texte en clair   Échap = annuler',
            ['c' => 'stx', 't' => 'txt'], function ($fmt) use ($ids, $base, $kind, $sel, $label, $all): void {
                if ($fmt === 'stx') {
                    $this->exportPackage($ids, $base, $kind, $sel, $label);
                } elseif ($fmt === 'txt') {
                    $this->exportText($ids, $base, $label, $all);
                }
            });
    }

    private function exportText(array $ids, string $base, string $label, bool $all): void
    {
        if (!$ids) {
            $this->app->info('Rien à exporter.');
            return;
        }
        $this->app->ask('Exporter ' . $label . ' en clair vers le dossier : ', Transfer::homeDir(), function ($dest) use ($ids, $base, $all): void {
            if ($dest === null || trim($dest) === '') {
                return;
            }
            $dest = rtrim(Transfer::cleanPath($dest), '/\\');
            if ($all) {
                $dest .= DIRECTORY_SEPARATOR . 'Securetxt-export-' . date('Y-m-d_His');
            }
            $this->app->confirm('Les fichiers exportés seront EN CLAIR (non chiffrés). Continuer ?', function () use ($ids, $base, $dest): void {
                $n = Transfer::export($this->app->vault, $ids, $base, $dest);
                $this->app->info($n . ' note(s) exportée(s) dans ' . $dest);
            });
        }, fn (string $v): array => Transfer::complete($v));
    }

    /** Export chiffré : dossier de destination, mot de passe (2 fois), un seul fichier .stx. */
    private function exportPackage(array $ids, string $base, string $kind, string $sel, string $label): void
    {
        $this->app->ask('Exporter ' . $label . ' chiffré vers le dossier : ', Transfer::homeDir(), function ($dest) use ($ids, $base, $kind, $sel): void {
            if ($dest === null || trim($dest) === '') {
                return;
            }
            $dest = rtrim(Transfer::cleanPath($dest), '/\\');
            $min = Package::MIN_PASSWORD;
            $this->app->askSecret('Mot de passe de l\'export (' . $min . ' caractères min.) : ', function ($pw) use ($ids, $base, $kind, $sel, $dest, $min): void {
                if ($pw === null || $pw === '') {
                    return;
                }
                if (mb_strlen($pw) < $min) {
                    $this->app->error('Mot de passe trop court : ' . $min . ' caractères minimum.');
                    return;
                }
                $this->app->askSecret('Confirme le mot de passe : ', function ($pw2) use ($pw, $ids, $base, $kind, $sel, $dest): void {
                    if ($pw2 === null) {
                        return;
                    }
                    if ($pw2 !== $pw) {
                        $this->app->error('Les deux mots de passe sont différents. Export annulé.');
                        return;
                    }
                    try {
                        [$n, $file] = Package::export($this->app->vault, $ids, $base, $kind, $sel, $dest, $pw);
                    } catch (\RuntimeException $e) {
                        $this->app->error($e->getMessage());
                        return;
                    }
                    $this->app->info($n . ' note(s) chiffrée(s) dans ' . $file . ' — garde bien ce mot de passe : sans lui, le fichier est illisible.');
                });
            });
        }, fn (string $v): array => Transfer::complete($v));
    }
}

// =====================================================================
//  Liste de résultats : recherche globale, ou liens et rétroliens d'une note
// =====================================================================
final class ListView implements View
{
    private const MAX = 500;

    private string $query = '';
    /** @var list<array{0:string,1:string,2:int,3:int,4:string,5:int}> id, chemin, ligne, colonne, texte, longueur */
    private array $results = [];
    private int $sel = 0;
    private int $top = 0;
    private int $bodyH = 20;
    private bool $follow = true;

    public function __construct(private App $app, private View $back, private string $mode, private ?string $target = null)
    {
        if ($mode === 'backlinks') {
            $this->backlinks();
        }
    }

    public function rawKeys(): bool { return false; }

    private function sortedNotes(): array
    {
        $paths = $this->app->vault->notes();
        uasort($paths, [Text::class, 'cmp']);
        return $paths;
    }

    private function search(): void
    {
        $this->results = [];
        $this->shown = [];
        $this->sel = $this->top = 0;
        $q = Text::fold(trim($this->query));
        if ($q === '') {
            return;
        }
        $qlen = mb_strlen($q);
        $v = $this->app->vault;
        // 1. les dossiers dont le nom correspond (ligne -2 = dossier)
        $folders = [];
        foreach ($v->explicitFolders() as $f) {
            for ($p = $f; $p !== ''; $p = Vault::parent($p)) {
                $folders[$p] = true;
            }
        }
        foreach ($v->notes() as $p) {
            for ($f = Vault::parent($p); $f !== ''; $f = Vault::parent($f)) {
                $folders[$f] = true;
            }
        }
        $folders = array_map('strval', array_keys($folders));
        usort($folders, [Text::class, 'cmp']);
        foreach ($folders as $f) {
            if (strpos(Text::fold(Vault::base($f)), $q) !== false) {
                $this->results[] = ['', $f, -2, 0, '', 0];
            }
        }
        // 2. les notes : leur nom (sans le dossier), puis leur contenu
        foreach ($this->sortedNotes() as $id => $p) {
            if (strpos(Text::fold(Vault::base($p)), $q) !== false) {
                $this->results[] = [$id, $p, -1, 0, '', 0];
            }
            $folded = $v->folded($id);
            if (strpos($folded, $q) === false) {
                continue;
            }
            $orig = explode("\n", $v->read($id));
            foreach (explode("\n", $folded) as $ln => $fl) {
                $b = strpos($fl, $q);
                if ($b === false) {
                    continue;
                }
                $this->results[] = [$id, $p, $ln, mb_strlen(substr($fl, 0, $b)), $orig[$ln] ?? '', $qlen];
                if (count($this->results) >= self::MAX) {
                    return;
                }
            }
        }
    }

    /**
     * Page des liens d'une note (Ctrl+B), en deux parties :
     *  1. les liens écrits dans la note, dans l'ordre où ils apparaissent : cette note → enfant ;
     *  2. les rétroliens, les notes qui pointent vers elle : parent → cette note.
     * Une boucle (directe A → B → A, ou plus longue A → B → C → A) est marquée ↺ avec son chemin.
     * Lignes : [id, chemin, ligne, colonne, texte, longueur, sorte, note liée, boucle]
     * sorte : 'head' (titre de partie), 'out' (lien sortant), 'in' (rétrolien).
     */
    private function backlinks(): void
    {
        $v = $this->app->vault;
        $cur = (string) $this->target;
        $curPath = (string) $v->path($cur);
        // graphe parent → enfants de tout le coffre (mêmes règles que l'arborescence : ni images, ni lien vers soi)
        $kids = [];
        $lines = [];
        foreach ($this->sortedNotes() as $id => $p) {
            $id = (string) $id;
            $content = $v->read($id);
            $kids[$id] = [];
            if (strpos($content, '[[') === false) {
                continue;
            }
            $folder = Vault::parent($p);
            foreach (explode("\n", $content) as $ln => $line) {
                if (strpos($line, '[[') === false || !preg_match_all(Vault::LINK_RE, $line, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($m[1] as $i => [$t]) {
                    if (strncmp(ltrim($t), 'img:', 4) === 0) {
                        continue;
                    }
                    $k = $this->app->resolve($t, $folder);
                    if ($k !== null && $k !== $id) {
                        $kids[$id][$k] = true;
                    }
                    $lines[$id][] = [$ln, mb_strlen(substr($line, 0, $m[0][$i][1])), $line, mb_strlen($m[0][$i][0]), $k];
                }
            }
        }
        $kids = array_map(fn ($a) => array_map('strval', array_keys($a)), $kids);

        // 1. liens de la note, dans l'ordre de la page
        $out = $lines[$cur] ?? [];
        $this->results[] = ['', '', -3, 0, 'Liens dans cette note (dans l\'ordre de la page)', 0, 'head', null, null];
        foreach ($out as [$ln, $col, $line, $len, $k]) {
            $loop = ($k === null || $k === $cur) ? null : $this->pathBetween($kids, (string) $k, $cur);
            $this->results[] = [$cur, $curPath, $ln, $col, $line, $len, 'out', $k, $loop ? array_merge([$cur], $loop) : null];
        }
        if (!$out) {
            $this->results[] = ['', '', -3, 0, '  aucun lien', 0, 'none', null, null];
        }
        // 2. rétroliens
        $this->results[] = ['', '', -3, 0, 'Notes qui pointent vers cette note', 0, 'head', null, null];
        $n = 0;
        foreach ($this->sortedNotes() as $id => $p) {
            $id = (string) $id;
            if ($id === $cur) {
                continue;
            }
            foreach ($lines[$id] ?? [] as [$ln, $col, $line, $len, $k]) {
                if ($k === $cur) {
                    $loop = $this->pathBetween($kids, $cur, $id);
                    $this->results[] = [$id, $p, $ln, $col, $line, $len, 'in', $id, $loop ? array_merge([$id], $loop) : null];
                    $n++;
                    break; // une ligne par note qui pointe ici
                }
            }
        }
        if ($n === 0) {
            $this->results[] = ['', '', -3, 0, '  aucune note ne pointe ici', 0, 'none', null, null];
        }
        $this->links = [count($out), $n];
        $this->sel = $this->step(0, 1);
    }

    /** @var array{0:int,1:int} nombre de liens sortants et de rétroliens */
    private array $links = [0, 0];

    /**
     * Plus court chemin $from → … → $to en suivant les liens (enfants), ou null.
     * @param array<string,list<string>> $kids @return list<string>|null ids, de $from à $to inclus
     */
    private function pathBetween(array $kids, string $from, string $to): ?array
    {
        $prev = [$from => null];
        $queue = [$from];
        while ($queue) {
            $n = array_shift($queue);
            foreach ($kids[$n] ?? [] as $k) {
                if (array_key_exists($k, $prev)) {
                    continue;
                }
                $prev[$k] = $n;
                if ($k === $to) {
                    $path = [$k];
                    for ($p = $n; $p !== null; $p = $prev[$p]) {
                        array_unshift($path, $p);
                    }
                    return $path;
                }
                $queue[] = $k;
            }
        }
        return null;
    }

    /** Première ligne choisissable à partir de $i dans le sens $dir (les titres de partie sont sautés). */
    private function step(int $i, int $dir): int
    {
        $n = count($this->results);
        for ($j = $i; $j >= 0 && $j < $n; $j += $dir) {
            if ($this->results[$j][2] !== -3) {
                return $j;
            }
        }
        return $this->sel;
    }

    /** Nom court d'une note : son nom, avec son dossier s'il diffère de celui de la note ouverte. */
    private function short(string $id): string
    {
        $v = $this->app->vault;
        $p = (string) $v->path($id);
        return Vault::parent($p) === Vault::parent((string) $v->path((string) $this->target)) ? Vault::base($p) : $p;
    }

    private function linkRow(int $w, array $r, bool $selected): string
    {
        $c = T::$c;
        [, , $ln, $col, $text, $mlen, $kind, $other, $loop] = $r;
        if ($ln === -3) {
            $row = new Row($w, $c['text']);
            return $row->add(' ')->add($text, $kind === 'head' ? $c['heading'] : $c['dim'])->done();
        }
        $row = new Row($w, $selected ? $c['sel'] : $c['text']);
        // couleur d'un élément du thème, sans le soulignement (flèches et boucles ne sont pas des liens cliquables)
        $s = fn (string $style) => $selected ? null
            : (in_array($style, ['link', 'linkMissing'], true) ? T::sgr([T::$raw[$style][0], T::$raw['text'][1], true, false]) : $c[$style]);
        $me = Vault::base((string) $this->app->vault->path((string) $this->target));
        $row->add('   ');
        if ($kind === 'out') {
            $row->add($me, $s('dim'))->add(' → ', $s('link'));
            if ($other === null) {
                $inner = mb_substr($text, $col + 2, $mlen - 4);
                $row->add($inner, $s('linkMissing'))->add('  (note à créer)', $s('dim'));
            } else {
                $row->add($this->short($other), $s('folder'))->add('  enfant', $s('dim'));
            }
        } else {
            $row->add($this->short((string) $other), $s('folder'))->add(' → ', $s('link'))->add($me, $s('dim'))
                ->add('  parent', $s('dim'));
        }
        if ($loop) {
            $row->add('   ↺ boucle : ', $s('linkMissing'))
                ->add(implode(' → ', array_map(fn ($id) => $this->short($id), $loop)), $s('linkMissing'));
        }
        $row->add('   :' . ($ln + 1) . '  ', $s('dim'));
        $lead = mb_strlen($text) - mb_strlen(ltrim($text));
        $room = $w - $row->used();
        $start = $lead;
        if ($col - $start > intdiv($room, 2)) {
            $start = max($lead, $col - intdiv($room, 3));
            $row->add('…', $s('dim'));
        }
        $row->add(mb_substr($text, $start, $col - $start), $s('dim'));
        $row->add(mb_substr($text, $col, $mlen), $selected ? null : $c['match']);
        $row->add(mb_substr($text, $col + $mlen), $s('dim'));
        return $row->done();
    }

    public function render(int $w, int $h): array
    {
        $c = T::$c;
        $search = $this->mode === 'search';
        $count = $search
            ? count($this->results) . (count($this->results) >= self::MAX ? '+' : '') . ' résultat(s) '
            : $this->links[0] . ' lien(s) · ' . $this->links[1] . ' rétrolien(s) ';
        $out = [$this->app->header(
            $search ? ' RECHERCHE DANS TOUT LE COFFRE' : ' LIENS → ' . $this->app->vault->path((string) $this->target),
            $count
        )];
        $input = new Row($w, $search ? $c['input'] : $c['text']);
        if ($search) {
            $input->add(' > ', $c['inputLabel'])->add($this->query);
        } else {
            $input->add(' A → B : A contient un lien vers B (B est l\'enfant de A)    ↺ boucle : le chemin revient à son départ', $c['dim']);
        }
        $out[] = $input->done();

        $this->bodyH = $h - 3;
        if ($this->follow) {
            if ($this->sel < $this->top) {
                $this->top = $this->sel;
            }
            if ($this->sel >= $this->top + $this->bodyH) {
                $this->top = $this->sel - $this->bodyH + 1;
            }
        }
        $this->top = max(0, min($this->top, count($this->results) - 1));
        for ($i = 0; $i < $this->bodyH; $i++) {
            $idx = $this->top + $i;
            $r = $this->results[$idx] ?? null;
            if ($r === null) {
                $row = new Row($w, $c['text']);
                if ($i === 0 && !$this->results && ($this->query !== '' || !$search)) {
                    $row->add('  Aucun résultat.', $c['dim']);
                }
                $out[] = $row->done();
                continue;
            }
            $out[] = $search ? $this->resultRow($w, $r, $idx === $this->sel) : $this->linkRow($w, $r, $idx === $this->sel);
        }
        $out[] = $this->app->footer([['key:DOWN', 'Choisir'], ['list.open', 'Ouvrir'], ['list.back', 'Retour']]);
        $cursor = $search ? [min($w - 1, 3 + mb_strlen($this->query)), 1] : null;
        return [$out, $cursor];
    }

    /** @var array<string,string> chemin affiché par note, recalculé à chaque recherche */
    private array $shown = [];

    /** Chemin tel qu'on le voit dans l'arborescence (dossiers, puis notes parentes). */
    private function shownPath(string $id, string $path): string
    {
        return $this->shown[$id] ??= ($this->app->tree?->treePath($id) ?? $path);
    }

    private function resultRow(int $w, array $r, bool $selected): string
    {
        $c = T::$c;
        [, $path, $ln, $col, $text, $mlen] = $r;
        $row = new Row($w, $selected ? $c['sel'] : $c['text']);
        if ($ln === -2) {
            return $row->add(' ')->add($path . '/', $selected ? null : $c['folder'])
                ->add('  (dossier)', $selected ? null : $c['dim'])->done();
        }
        $row->add(' ')->add($this->shownPath($r[0], $path), $selected ? null : $c['folder']);
        if ($ln < 0) {
            return $row->add('  (nom de la note)', $selected ? null : $c['dim'])->done();
        }
        $row->add(':' . ($ln + 1) . '  ', $selected ? null : $c['dim']);
        $lead = mb_strlen($text) - mb_strlen(ltrim($text));
        $room = $w - $row->used();
        $start = $lead;
        if ($col - $start > intdiv($room, 2)) {
            $start = max($lead, $col - intdiv($room, 3));
            $row->add('…');
        }
        $row->add(mb_substr($text, $start, $col - $start));
        $row->add(mb_substr($text, $col, $mlen), $c['match']);
        $row->add(mb_substr($text, $col + $mlen));
        return $row->done();
    }

    public function handle(string $k): void
    {
        $this->follow = true;
        $n = count($this->results);
        $page = max(1, $this->bodyH - 1);
        switch ($k) {
            case 'UP': $this->sel = max(0, $this->sel - 1); $this->skip(-1); return;
            case 'DOWN': $this->sel = max(0, min($n - 1, $this->sel + 1)); $this->skip(1); return;
            case 'PGUP': $this->sel = max(0, $this->sel - $page); $this->skip(-1); return;
            case 'PGDN': $this->sel = max(0, min($n - 1, $this->sel + $page)); $this->skip(1); return;
            case 'BACKSPACE':
            case 'C-BACKSPACE':
                if ($this->mode === 'search' && $this->query !== '') {
                    $this->query = $k === 'BACKSPACE' ? mb_substr($this->query, 0, -1) : '';
                    $this->search();
                }
                return;
        }
        if (($a = $this->app->keys->action('list', $k)) !== null) {
            $this->perform($a);
            return;
        }
        if ($this->mode !== 'search') {
            return;
        }
        if (strncmp($k, 'PASTE:', 6) === 0) {
            $k = strtok(substr($k, 6), "\n") ?: '';
        } elseif ($k === 'C-V') {
            $k = strtok($this->app->clip->paste(), "\n") ?: '';
        } elseif (mb_strlen($k) !== 1) {
            return;
        }
        $this->query .= $k;
        $this->search();
    }

    /** Page des liens : la sélection ne s'arrête pas sur un titre de partie. */
    private function skip(int $dir): void
    {
        if ($this->mode === 'search' || ($this->results[$this->sel][2] ?? 0) !== -3) {
            return;
        }
        $j = $this->step($this->sel, $dir);
        $this->sel = $j !== $this->sel ? $j : $this->step($this->sel, -$dir);
    }

    public function perform(string $a): void
    {
        if ($a === 'list.back') {
            $this->app->view = $this->back;
        } elseif ($a === 'list.open' && ($r = $this->results[$this->sel] ?? null)) {
            if ($r[2] === -3) {
                return;
            }
            if (($r[6] ?? '') === 'out' && $r[7] !== null) {
                $this->app->openFromList($this->back, (string) $r[7], 0, 0); // ouvre la note enfant
                return;
            }
            if ($r[2] === -2) {
                $this->app->openFolderFromList($this->back, $r[1]);
                return;
            }
            $this->app->openFromList($this->back, $r[0], max(0, $r[2]), $r[3]);
        }
    }

    public function mouse(string $kind, int $x, int $y, string $mods): void
    {
        if ($kind === 'wheelup' || $kind === 'wheeldown') {
            $this->top = max(0, $this->top + ($kind === 'wheelup' ? -3 : 3));
            $this->follow = false;
            return;
        }
        $idx = $this->top + $y - 2;
        if ($kind !== 'press' || $y < 2 || !isset($this->results[$idx]) || $this->results[$idx][2] === -3) {
            return;
        }
        $this->sel = $idx;
        $this->follow = true;
        if ($this->app->clicks >= 2) {
            $this->perform('list.open');
        }
    }
}

// =====================================================================
//  Notes d'exemple créées avec un nouveau coffre
// =====================================================================
final class Welcome
{
    public static function seed(Vault $v): void
    {
        $v->createNote('Bienvenue', <<<TXT
# Bienvenue dans Securetxt

Chaque note est chiffrée sur le disque : sans l'application et ton
mot de passe, le dossier du coffre ne contient que du bruit.

## Les liens entre notes
Écris un nom entre doubles crochets : "j'ai envoyé le contrat par [[mail]]"
Mets le curseur sur le lien et fais Ctrl+O (ou Ctrl+clic) pour ouvrir la note enfant.

  - lien vert  : la note existe
  - lien jaune : elle n'existe pas encore, Ctrl+O la crée : [[idées/Ma prochaine idée]]

Échap revient à la note d'où tu viens (la note parente).
Ctrl+B liste toutes les notes qui pointent vers la note ouverte.

## Notes parentes et enfants
Une note qui contient un lien entre doubles crochets devient la note PARENTE,
la note visée devient son ENFANT. Cette note-ci est le parent de "mail".

Dans l'arborescence, une note qui a des enfants porte un symbole :
  ►  Bienvenue        les enfants sont cachés
  ▼  Bienvenue        les enfants sont affichés en dessous :
       |- mail

  Espace   afficher / cacher les enfants
  →        afficher les enfants
  ←        cacher les enfants, ou remonter à la note parente
  Entrée   ouvrir la note
La barre du bas rappelle la touche quand la note sélectionnée a des enfants.

  - Les dossiers gardent [+] / [-] : le symbole ► / ▼ est réservé aux notes.
  - Tout est replié au lancement de l'application.
  - Un enfant rangé dans le même dossier que son parent n'apparaît que sous
    son parent ("mail" n'est plus listée seule). S'il est rangé dans un autre
    dossier, il reste aussi visible dans son dossier.
  - Une note liée par plusieurs notes apparaît sous chacune d'elles.
  - Boucle (A pointe vers B qui pointe vers A) : marquée ↺.
  - Les liens vers des notes pas encore créées ne comptent pas comme enfants.

## Raccourcis
  Ctrl+S  enregistrer            Ctrl+F  chercher partout
  Ctrl+O  ouvrir le lien         Ctrl+B  liens et rétroliens
  Ctrl+Z  annuler                Ctrl+Y  rétablir
  Ctrl+C  copier                 Ctrl+X  couper
  Ctrl+V  coller                 Ctrl+A  tout sélectionner
  Ctrl+K  supprimer la ligne     Alt+Z   retour à la ligne auto
  Ctrl+P  paramètres             Ctrl+Q  quitter

## Sélection et déplacements
  Maj+flèches          sélectionner
  Ctrl+← / →           mot précédent / suivant
  Ctrl+Maj+← / →       sélectionner mot par mot
  Ctrl+Maj+↑ / ↓       sélectionner ligne par ligne
  Ctrl+Retour arr.     effacer le mot à gauche
  Ctrl+Suppr           effacer le mot à droite
  Maj+Entrée           sauter une ligne au début de la ligne

## Souris
  Clic pour placer le curseur, glisser pour sélectionner.
  Double-clic : un mot. Triple-clic : la ligne.
  Dans l'arborescence, clic sur ► / ▼ pour afficher ou cacher les enfants.
  Les touches de la barre du bas sont cliquables.

## Arborescence
  N  nouvelle note    D  nouveau dossier    R  renommer
  I  importer         e  exporter           E  tout exporter
  L  verrouiller      Espace / → / ←  enfants d'une note (voir plus haut)

## Export chiffré
  e ou E, puis C : la sélection (ou tout le coffre) part dans UN fichier .stx,
  protégé par un mot de passe choisi pour l'occasion.
  I sur un fichier .stx : Securetxt demande son mot de passe, puis range les
  notes ici, protégées par le mot de passe du coffre.

Tous les raccourcis se changent dans Ctrl+P.
Les couleurs aussi, dont celle du symbole ► / ▼ (Ctrl+P > Couleurs).
TXT);
        $v->createNote('mail', "Bonjour monsieur,\n\nVeuillez trouver ci-joint le contrat signé.\n");
        $v->createFolder('idées');
    }
}
