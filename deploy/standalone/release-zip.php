<?php

declare(strict_types=1);

/*
 * ADR-006 (Phase X3) — pack a release folder into a ZIP, or unpack one, with
 * PHP's own ZipArchive: no `zip`/`unzip` needed (shared hosting often has
 * neither, and Windows has no `zip`).
 *
 *   php release-zip.php pack   <folder> <release.zip>
 *   php release-zip.php unpack <release.zip> <empty-folder>
 *
 * Unpacking refuses absolute paths and ".." in entry names (no file may land
 * outside the folder).
 */

if (! class_exists(ZipArchive::class)) {
    fwrite(STDERR, "PHP's zip extension is needed (ext-zip).\n");
    exit(1);
}

[$script, $action, $from, $to] = array_pad($argv, 4, null);

if ($action === 'pack' && is_dir((string) $from) && $to !== null) {
    $root = rtrim(realpath($from), DIRECTORY_SEPARATOR);
    $zip = new ZipArchive();
    if ($zip->open($to, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fwrite(STDERR, "Cannot write {$to}.\n");
        exit(1);
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
    $count = 0;
    foreach ($files as $file) {
        if (! $file->isFile()) {
            continue;
        }
        $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $zip->addFile($file->getPathname(), $name);
        // Keep scripts runnable once unpacked on Linux.
        $mode = str_ends_with($name, '.sh') || $name === 'artisan' ? 0755 : 0644;
        $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, ($mode | 0100000) << 16);
        $count++;
    }
    if (! $zip->close()) {
        fwrite(STDERR, "Writing {$to} failed.\n");
        exit(1);
    }
    echo "{$count} files in {$to}\n";
    exit(0);
}

if ($action === 'unpack' && is_file((string) $from) && $to !== null) {
    $zip = new ZipArchive();
    if ($zip->open($from) !== true) {
        fwrite(STDERR, "{$from} is not a readable ZIP.\n");
        exit(1);
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if ($name === '' || str_starts_with($name, '/') || preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $name) || preg_match('#^[A-Za-z]:#', $name)) {
            fwrite(STDERR, "Refused: the ZIP holds an unsafe path ({$name}).\n");
            exit(1);
        }
    }
    if (! is_dir($to) && ! mkdir($to, 0755, true)) {
        fwrite(STDERR, "Cannot create {$to}.\n");
        exit(1);
    }
    if (! $zip->extractTo($to)) {
        fwrite(STDERR, "Unpacking {$from} failed.\n");
        exit(1);
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $zip->getExternalAttributesIndex($i, $opsys, $attr);
        if ($opsys === ZipArchive::OPSYS_UNIX && ($attr >> 16) & 0111) {
            @chmod($to.'/'.$zip->getNameIndex($i), 0755);
        }
    }
    $zip->close();
    echo "Unpacked into {$to}\n";
    exit(0);
}

fwrite(STDERR, "Usage: php release-zip.php pack <folder> <release.zip> | unpack <release.zip> <folder>\n");
exit(1);
