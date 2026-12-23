<?php
use PHPUnit\Framework\TestCase;

/**
 * A view's $this is CI_Loader, which only holds what existed when the view
 * started. Loading a library inside the view and reading it from $this yields
 * "Undefined property: CI_Loader::$x" — the mini-cart did exactly that.
 */
class ViewLibraryAccessTest extends TestCase
{
    public function testNoViewReadsALibraryItLoadsThroughItsOwnThis()
    {
        $offenders = array();
        $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/application/views'));
        foreach ($views as $file) {
            if (substr($file->getFilename(), -4) !== '.php') continue;
            if (preg_match('/\$this->load->(library|model)\(/', file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getPathname();
            }
        }
        $this->assertSame(array(), $offenders, 'use $ci = &get_instance(); inside views');
    }
}
