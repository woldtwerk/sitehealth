<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Favicon;

use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\sitehealth_core\Entity\Project;

/**
 * Keeps the local copy of a project's favicon in the public files.
 *
 * The name holds the project UUID and a hash of the content, so it cannot be
 * guessed and nobody can probe which sites are monitored.
 */
final class FaviconStore {

  /**
   * The directory of the icons.
   */
  private const DIRECTORY = 'public://sitehealth/favicons';

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
  ) {}

  /**
   * Writes the icon.
   *
   * Does not change the project: the caller saves the returned URI and then
   * removes the previous file, so a failed save loses nothing.
   *
   * @return string
   *   The URI of the stored file.
   *
   * @throws \Drupal\Core\File\Exception\FileException
   *   When the file cannot be written.
   */
  public function store(Project $project, string $bytes, string $ext): string {
    $directory = self::DIRECTORY;
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new FileException('The favicon directory is not writable.');
    }
    $uri = sprintf('%s/%s-%s.%s', $directory, $project->uuid(), substr(sha1($bytes), 0, 12), $ext);
    $this->fileSystem->saveData($bytes, $uri, FileExists::Replace);
    return $uri;
  }

  /**
   * Removes the project's favicon file.
   */
  public function delete(Project $project): void {
    $uri = $project->getFaviconUri();
    if ($uri !== NULL) {
      $this->remove($uri);
    }
  }

  /**
   * Deletes a file, only inside the favicon directory.
   */
  public function remove(string $uri): void {
    if (!str_starts_with($uri, self::DIRECTORY . '/') || str_contains($uri, '..')) {
      return;
    }
    try {
      $this->fileSystem->delete($uri);
    }
    catch (FileException) {
      // Nothing to clean up that the next store would not replace.
    }
  }

}
