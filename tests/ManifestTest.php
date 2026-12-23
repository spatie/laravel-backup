<?php

use Spatie\Backup\Tasks\Backup\Manifest;
use Spatie\Backup\Tests\TestSupport\ChunkedFileStreamWrapper;

beforeEach(function () {
    $this->initializeTempDirectory();

    $this->pathToManifest = "{$this->getTempDirectory()}/manifest.txt";

    $this->manifest = new Manifest($this->pathToManifest);
});

it('will create an empty file when it is instantiated', function () {
    expect($this->pathToManifest)->toBeFile();

    expect(filesize($this->pathToManifest))->toEqual(0);
});

it('provides a factory method', function () {
    expect(Manifest::create($this->pathToManifest))->toBeInstanceOf(Manifest::class);
});

it('can determine its own path', function () {
    expect($this->pathToManifest)->toBe($this->manifest->path());
});

it('can count the amount of files in it', function () {
    expect($this->manifest->count())->toBe(0);
});

it('implements the countable interface', function () {
    expect($this->manifest)->toHaveCount(0);
});

test('a file can be added to it', function () {
    $this->manifest->addFiles($this->getStubDirectory().'/file1');

    expect($this->manifest->count())->toBe(1);
});

test('an array of files can be added to it', function () {
    $testFiles = getManifestTestFiles();

    expect(count($testFiles))->toBeGreaterThan(0);

    $this->manifest->addFiles($testFiles);

    expect($this->manifest)->toHaveCount(count($testFiles));
});

it('counts its files when a userland stream wrapper serves file://', function (int $numberOfFiles) {
    $testFiles = [];

    for ($index = 0; $index < $numberOfFiles; $index++) {
        $testFiles[] = $this->getStubDirectory()."/file{$index}.txt";
    }

    $this->manifest->addFiles($testFiles);

    expect(ChunkedFileStreamWrapper::wrap(fn () => $this->manifest->count()))->toBe(count($testFiles));

    expect(iterator_to_array($this->manifest->files()))->toBe($testFiles);
})->with([0, 1, 3, 10000]);

it('restores the native file wrapper after the callback finishes', function (bool $throws) {
    try {
        ChunkedFileStreamWrapper::wrap(function () use ($throws) {
            if ($throws) {
                throw new RuntimeException('Callback failed');
            }
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Callback failed');
    }

    $handle = fopen($this->pathToManifest, 'r');

    try {
        expect(stream_get_meta_data($handle)['wrapper_type'])->toBe('plainfile');
    } finally {
        fclose($handle);
    }
})->with([false, true]);

it('will not add an empty path', function () {
    $this->manifest->addFiles('');

    expect($this->manifest)->toHaveCount(0);
});

it('does not open the manifest when there are no paths to append', function () {
    unlink($this->pathToManifest);

    $this->manifest->addFiles((function () {
        yield '';
        yield '0';
    })());

    expect(file_exists($this->pathToManifest))->toBeFalse();
});

it('writes generator paths in order and preserves already written paths after an exception', function () {
    $this->manifest->addFiles('first');

    $paths = (function () {
        yield '';
        yield 'second';
        yield '0';
        yield 'third';
        throw new RuntimeException('Selection failed');
    })();

    expect(fn () => $this->manifest->addFiles($paths))->toThrow(RuntimeException::class, 'Selection failed');

    $this->manifest->addFiles('fourth');

    expect(file_get_contents($this->pathToManifest))->toBe(implode(PHP_EOL, ['first', 'second', 'third', 'fourth', '']));
});

it('fails rather than silently truncating the manifest when storage is full', function () {
    unlink($this->pathToManifest);
    symlink('/dev/full', $this->pathToManifest);

    expect(fn () => @$this->manifest->addFiles('cannot be written'))->toThrow(RuntimeException::class);
})->skip(! file_exists('/dev/full'), 'Requires a full device');

it('keeps spaces and tabs that are part of a file name', function () {
    $testFiles = [
        $this->getTempDirectory().'/contract.pdf ',
        $this->getTempDirectory()."/scan.jpg\t",
    ];

    $this->manifest->addFiles($testFiles);

    expect(iterator_to_array($this->manifest->files()))->toBe($testFiles);
});

it('can return a generator to loop over all the files in the manifest', function () {
    $testFiles = getManifestTestFiles();

    $this->manifest->addFiles($testFiles);

    expect($this->manifest->files())->toBeInstanceOf(Generator::class);

    $i = 0;
    foreach ($this->manifest->files() as $filePath) {
        expect($filePath)->toBe($testFiles[$i++]);
    }
});

function getManifestTestFiles(): array
{
    return collect(range(1, 3))
        ->map(fn (int $number) => test()->getStubDirectory()."/file{$number}.txt")
        ->toArray();
}
