<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\CssPreprocessor;

/**
 * A CssPreprocessor that compiles its sources in the asset build.
 *
 * The Builder passes the library stylesheets the preprocessor applies to and
 * writes the returned CSS to content-hashed files, recorded in the manifest.
 * At render time asset_pipeline swaps each source for its compiled file, so
 * pages never compile and never ship a source.
 */
interface BuildAwareInterface {

  /**
   * A short hash of everything besides the sources that changes the output.
   *
   * Cheap, no process: dev mode compares it on every request.
   */
  public function fingerprint(): string;

  /**
   * Compiles sources into plain CSS.
   *
   * Relative url() paths in the returned CSS must stay relative to the
   * source file; the Builder rebases them for the new location.
   *
   * @param \Drupal\asset_pipeline\CssPreprocessor\CssBuildRequest $request
   *   The sources.
   *
   * @return \Drupal\asset_pipeline\CssPreprocessor\CssBuildResult
   *   The CSS of each source (NULL for a failed one) and the files read.
   */
  public function build(CssBuildRequest $request): CssBuildResult;

}
