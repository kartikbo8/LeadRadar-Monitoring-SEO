<?php

namespace App\Services;

/**
 * Turns a health-check problem (a browser error message or an off-screen element) into a plain
 * explanation, fix steps and, where a generic fix exists, starter CSS or JavaScript to test.
 */
class FixAdvisor
{
    public function __construct(private TrackingScripts $trackingScripts) {}

    /**
     * @return array{problem: string, steps: list<string>, css: string, js: string, code_note: string, third_party: bool, console_check: string}
     */
    public function advise(string $issue, ?string $selector = null): array
    {
        $scriptUrl = $this->scriptUrl($issue);
        $trackingService = $scriptUrl !== null ? $this->trackingScripts->serviceName($scriptUrl) : null;

        if ($selector !== null && $selector !== '') {
            return $this->offScreenAdvice($selector);
        }

        if ($trackingService !== null) {
            return $this->advice(
                "This error happens inside {$trackingService}'s own script, not in your website's code. Visitors do not see it and your pages keep working; at most, some {$trackingService} data may be missing.",
                [
                    "Open your website in Chrome, press F12, go to Console, paste the check below and press Enter. It shows whether the {$trackingService} code is installed twice.",
                    'If it is installed twice (for example in the website code and in Google Tag Manager), remove one copy.',
                    "Otherwise replace the code with the latest snippet from your {$trackingService} account, and remove any old copies left in the theme or plugins.",
                    'If the error does not appear in your own Chrome Console, it came from the automated scan browser and can be ignored.',
                ],
                codeNote: "There is no JavaScript to add to your site for this. Code on your site cannot fix a bug inside {$trackingService}'s script, so this box cannot test a fix for it.",
                thirdParty: true,
                consoleCheck: $this->duplicateScriptCheck($trackingService),
            );
        }

        if (preg_match("/Cannot read propert(?:y|ies) of (null|undefined)(?: \\(reading '([^']+)'\\))?|(\\S+) is (null|undefined)/i", $issue, $matches) === 1) {
            $property = $matches[2] ?? '';

            return $this->advice(
                'A script tried to use something that does not exist on this page'.($property !== '' ? " (it wanted \"{$property}\")" : '').'. Usually the script looks for an element that is missing on this page, or runs before the page has finished loading.',
                [
                    'Open the file and line shown after "at" in the error (F12 → Sources) to find the code.',
                    'Check that the element the code looks for exists on this page, or only load that script on pages that have it.',
                    'Wrap the code so it waits for the page and skips when the element is missing, like the example below.',
                ],
                js: "// Wait for the page, and skip when the element is missing.\ndocument.addEventListener('DOMContentLoaded', () => {\n    const element = document.querySelector('#your-element'); // change to the real selector\n\n    if (!element) {\n        return;\n    }\n\n    // ...put the original code that uses the element here...\n});",
                codeNote: 'This is a template: change #your-element and move your own code inside it before testing.',
            );
        }

        if (preg_match('/(?:ReferenceError: )?([\\w$.]+) is not defined/i', $issue, $matches) === 1) {
            $name = $matches[1];
            $isJquery = in_array($name, ['$', 'jQuery'], true);

            return $this->advice(
                $isJquery
                    ? 'A script uses jQuery ($) before jQuery has loaded, or jQuery is not on this page at all.'
                    : "A script uses \"{$name}\", but the library or code that provides it has not loaded yet or is missing.",
                [
                    $isJquery
                        ? 'Make sure the jQuery script tag comes before every script that uses $ or jQuery.'
                        : "Find the script that defines \"{$name}\" and make sure it loads before the code that uses it.",
                    'If a plugin loads scripts with async or defer, check that the order is still correct.',
                    'As a safety net, only run the code when the library exists, like the example below.',
                ],
                js: "// Only run the code when {$name} has loaded.\nif (typeof {$name} !== 'undefined') {\n    // ...original code that uses {$name}...\n}",
                codeNote: 'This is a template: move your own code inside it before testing.',
            );
        }

        if (preg_match('/([\\w$.]+) is not a function/i', $issue, $matches) === 1) {
            return $this->advice(
                "The code calls \"{$matches[1]}()\", but that function does not exist. Often a plugin is missing, loaded twice in different versions, or loaded too late.",
                [
                    'Check that the plugin or library providing this function is loaded on the page.',
                    'Look for the same library (for example jQuery) loaded twice; the second copy can wipe out plugins added to the first.',
                    'Update the theme or plugin if the function was renamed in a newer version.',
                ],
            );
        }

        if (preg_match('/SyntaxError|Unexpected token|Unexpected end of input|Invalid or unexpected token/i', $issue) === 1) {
            return $this->advice(
                'A script file has a typing mistake, so the browser cannot run any of it. Features that rely on that file stop working.',
                [
                    'Open the file and line shown after "at" in the error and look for a missing bracket, quote or comma.',
                    'If the file is from a plugin or theme, update or reinstall it; a cut-off file upload can cause this too.',
                ],
            );
        }

        if (preg_match('/CORS|Cross-Origin|Access-Control-Allow-Origin/i', $issue) === 1) {
            return $this->advice(
                'The browser blocked a file or request from another website because that site does not allow it (a CORS rule).',
                [
                    'If the file is on your own server or CDN, ask your developer or host to allow your domain in the Access-Control-Allow-Origin header.',
                    'Otherwise, host a copy of the file on your own domain.',
                ],
            );
        }

        if (preg_match('/Mixed Content|insecure/i', $issue) === 1) {
            return $this->advice(
                'This secure HTTPS page loads a file over insecure HTTP, so the browser blocks it.',
                ['Change the file address from http:// to https:// in the page, theme or plugin settings.'],
            );
        }

        if (preg_match('/Failed to load resource|net::ERR_|status of 4\\d\\d|status of 5\\d\\d|404/i', $issue) === 1) {
            return $this->advice(
                'A file the page needs (image, style or script) could not be downloaded, so part of the page may look broken or not work.',
                [
                    'Open the file address in a new tab to see whether it really is missing.',
                    'Re-upload the file, or fix the address in the page, theme or plugin settings.',
                ],
            );
        }

        return $this->advice(
            'The browser reported a script error on this page. Some buttons, forms or effects may not work.',
            [
                'Open the page in Chrome, press F12 and look at the Console tab for the same message.',
                'Click the file name next to the error to jump to the exact line, then share it with your developer.',
                'If the file belongs to a plugin or theme, update it to the latest version.',
            ],
        );
    }

    /**
     * @return array{problem: string, steps: list<string>, css: string, js: string, code_note: string, third_party: bool, console_check: string}
     */
    private function offScreenAdvice(string $selector): array
    {
        return $this->advice(
            "The element {$selector} is wider than the screen, so the page scrolls sideways or content is cut off on small screens.",
            [
                'Click "Use this code" to fill in the CSS below, then "Run test" to compare the page before and after.',
                'If it still overflows, the fixed width may be on an element inside it; set max-width: 100% on that one too.',
                'When the test looks right, add the CSS to your theme\'s custom CSS.',
            ],
            css: "{$selector} {\n    max-width: 100%;\n    box-sizing: border-box;\n    overflow-wrap: anywhere;\n}\n\n/* Images, videos and tables inside it */\n{$selector} img,\n{$selector} video,\n{$selector} iframe,\n{$selector} table {\n    max-width: 100%;\n    height: auto;\n}",
            codeNote: 'Ready to test as it is.',
        );
    }

    /**
     * @param  list<string>  $steps
     * @return array{problem: string, steps: list<string>, css: string, js: string, code_note: string, third_party: bool, console_check: string}
     */
    private function advice(string $problem, array $steps, string $css = '', string $js = '', string $codeNote = '', bool $thirdParty = false, string $consoleCheck = ''): array
    {
        return [
            'problem' => $problem,
            'steps' => $steps,
            'css' => $css,
            'js' => $js,
            'code_note' => $codeNote,
            'third_party' => $thirdParty,
            'console_check' => $consoleCheck,
        ];
    }

    /**
     * Code to paste in the browser console that lists the service's scripts on the page and
     * flags any loaded more than once, the most common cause of errors inside tracking scripts.
     */
    private function duplicateScriptCheck(string $serviceName): string
    {
        $hosts = json_encode($this->trackingScripts->hostsFor($serviceName));

        return <<<JS
            // Lists every {$serviceName} script on this page and flags any that load twice.
            {
                const hosts = {$hosts};
                const scripts = [...document.scripts]
                    .map((script) => script.src)
                    .filter((src) => src && hosts.some((host) => {
                        const hostname = new URL(src).hostname;
                        return hostname === host || hostname.endsWith('.' + host);
                    }));
                console.table(scripts);
                const repeated = [...new Set(scripts.filter((src, index) => scripts.indexOf(src) !== index))];
                console.log(repeated.length
                    ? 'Loaded more than once, remove one copy: ' + repeated.join(', ')
                    : 'No script is loaded twice. Check the table for two different account or tag IDs.');
            }
            JS;
    }

    /**
     * The script address in an "(at https://…/file.js:2:49124)" style error, if any.
     */
    private function scriptUrl(string $issue): ?string
    {
        return preg_match('#https?://[^\s)\'"]+#', $issue, $matches) === 1 ? $matches[0] : null;
    }
}
