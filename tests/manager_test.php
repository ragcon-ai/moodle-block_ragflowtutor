<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace block_ragflowtutor;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\RequestInterface;

/**
 * Unit tests for the Tutor block's file-manager helper logic.
 *
 * @package    block_ragflowtutor
 * @copyright  2026 RAGcon GmbH <info@ragcon.ai>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(manager::class)]
final class manager_test extends \advanced_testcase {
    /**
     * Invoke a protected static method of manager via reflection.
     *
     * @param string $method
     * @param array $args
     * @return mixed
     */
    private static function call(string $method, array $args) {
        $m = new \ReflectionMethod(manager::class, $method);
        $m->setAccessible(true);
        return $m->invokeArgs(null, $args);
    }

    /**
     * run_to_status(): DONE or any parsed chunks = green; FAIL/CANCEL = red; otherwise yellow.
     *
     * @return void
     */
    public function test_run_to_status(): void {
        $this->assertSame('green', self::call('run_to_status', ['DONE', 0]));
        $this->assertSame('green', self::call('run_to_status', ['done', 5]));
        $this->assertSame('green', self::call('run_to_status', ['RUNNING', 3]), 'any chunks present = green');
        $this->assertSame('red', self::call('run_to_status', ['FAIL', 0]));
        $this->assertSame('red', self::call('run_to_status', ['CANCEL', 0]));
        $this->assertSame('yellow', self::call('run_to_status', ['UNSTART', 0]));
        $this->assertSame('yellow', self::call('run_to_status', ['RUNNING', 0]));
    }

    /**
     * manageable(): only a Moodle-managed "This course" knowledge base (kbid set + datasource thiscourse)
     * offers file management.
     *
     * @return void
     */
    public function test_manageable(): void {
        $mk = fn(string $ds, string $kbid): \stdClass => (object) ['datasource' => $ds, 'kbid' => $kbid];
        $this->assertTrue(self::call('manageable', [$mk('thiscourse', 'kb1')]));
        $this->assertFalse(self::call('manageable', [$mk('thiscourse', '')]), 'no kb = not manageable');
        $this->assertFalse(self::call('manageable', [$mk('wholekb', 'kb1')]), 'whole KB = not manageable');
        $this->assertFalse(self::call('manageable', [$mk('thismoodle', 'kb1')]));
        $this->assertFalse(self::call('manageable', [$mk('external', 'kb1')]));
    }

    /**
     * locked_after_creation(): the block is locked once it carries a chatid or a kbid; a fresh, unbound
     * block (or empty/whitespace values) is not.
     *
     * @return void
     */
    public function test_locked_after_creation(): void {
        $this->assertFalse(manager::locked_after_creation(new \stdClass()), 'fresh block = not locked');
        $this->assertFalse(manager::locked_after_creation((object) ['chatid' => '', 'kbid' => '']));
        $this->assertFalse(manager::locked_after_creation((object) ['chatid' => '   ']), 'whitespace only');
        $this->assertTrue(manager::locked_after_creation((object) ['chatid' => 'c1']), 'assistant bound');
        $this->assertTrue(manager::locked_after_creation((object) ['kbid' => 'k1']), 'own KB bound');
        $this->assertTrue(manager::locked_after_creation((object) ['chatid' => 'c1', 'kbid' => 'k1']));
    }

    /**
     * upload_limit_bytes(): the stored MB setting is converted to bytes and never unlimited.
     *
     * @return void
     */
    public function test_upload_limit_bytes(): void {
        $this->resetAfterTest();
        set_config('uploadlimit', 50, 'block_ragflowtutor');
        $this->assertSame(50 * 1024 * 1024, manager::upload_limit_bytes());
        set_config('uploadlimit', 0, 'block_ragflowtutor');
        $this->assertSame(500 * 1024 * 1024, manager::upload_limit_bytes(), '0 MB (formerly unlimited) = maximum');
        set_config('uploadlimit', 9999, 'block_ragflowtutor');
        $this->assertSame(500 * 1024 * 1024, manager::upload_limit_bytes(), 'never above the maximum');
    }

    /**
     * effective_upload_limit_bytes(): the smaller of the block limit and Moodle's max.
     *
     * @return void
     */
    public function test_effective_upload_limit_bytes(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->maxbytes = 100 * 1024 * 1024;

        // A large block limit -> Moodle's configured maximum.
        set_config('uploadlimit', 500, 'block_ragflowtutor');
        $this->assertSame(
            (int) get_max_upload_file_size($CFG->maxbytes),
            manager::effective_upload_limit_bytes()
        );

        // A small block limit (1 MB) is the binding one (below Moodle's max).
        set_config('uploadlimit', 1, 'block_ragflowtutor');
        $this->assertSame(1 * 1024 * 1024, manager::effective_upload_limit_bytes());
    }

    /**
     * status_message(): the status-dot hover text follows the assistant/KB state — a missing assistant or
     * (for a Moodle KB) a missing/linking knowledge base each win, otherwise a "ready" summary.
     *
     * @return void
     */
    public function test_status_message(): void {
        $base = ['chatstatus' => 'green', 'kbstatus' => 'green', 'chatname' => 'Asst', 'kbname' => 'KB', 'files' => []];
        $ready = (object) ['assistant' => 'Asst', 'kb' => 'KB', 'count' => 0];

        $this->assertSame(
            get_string('status:chatmissing', 'block_ragflowtutor'),
            self::call('status_message', [array_merge($base, ['chatstatus' => 'red']), true])
        );
        $this->assertSame(
            get_string('status:kbmissing', 'block_ragflowtutor'),
            self::call('status_message', [array_merge($base, ['kbstatus' => 'red']), true])
        );
        $this->assertSame(
            get_string('status:linking', 'block_ragflowtutor'),
            self::call('status_message', [array_merge($base, ['kbstatus' => 'yellow']), true])
        );
        $this->assertSame(
            get_string('status:ready', 'block_ragflowtutor', $ready),
            self::call('status_message', [$base, true])
        );
        $this->assertSame(
            get_string('status:readysimple', 'block_ragflowtutor', $ready),
            self::call('status_message', [$base, false])
        );
    }

    /**
     * A Tutor block owning the knowledge base kb1, plus an enabled provider; the current user is the admin.
     *
     * @return int The block instance id.
     */
    private function managed_block(): int {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $DB->insert_record('ai_providers', (object) [
            'name' => 'RAGflow',
            'provider' => 'aiprovider_ragflow\\provider',
            'enabled' => 1,
            'config' => json_encode(['baseurl' => 'https://ragflow.example.com', 'apikey' => 'k']),
            'actionconfig' => '{}',
        ]);
        $course = $this->getDataGenerator()->create_course();
        $record = $this->getDataGenerator()->create_block('ragflowtutor', (object) [
            'parentcontextid' => \context_course::instance($course->id)->id,
        ]);
        $config = (object) ['chatid' => 'chat1', 'kbid' => 'kb1', 'datasource' => 'thiscourse'];
        $DB->set_field('block_instances', 'configdata', base64_encode(serialize($config)), ['id' => $record->id]);
        return (int) $record->id;
    }

    /**
     * upload(): a large file is streamed – the memory needed does not grow with its size.
     *
     * @return void
     */
    public function test_upload_is_streamed(): void {
        $blockid = $this->managed_block();
        $size = 64 * 1024 * 1024;
        $path = make_request_directory() . '/big.txt';
        $handle = fopen($path, 'wb');
        ftruncate($handle, $size);
        fclose($handle);

        $sent = 0;
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append(function (RequestInterface $request) use (&$sent): Response {
            $body = $request->getBody();
            while (!$body->eof()) {
                $sent += strlen($body->read(65536));
            }
            return new Response(200, [], json_encode(['code' => 0, 'data' => [['id' => 'doc1']]]));
        });
        $mock->append(new Response(200, [], json_encode(['code' => 0])));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $result = manager::upload($blockid, $path, 'big.txt');
        $used = memory_get_peak_usage() - $before;

        $this->assertSame(['ok' => true, 'error' => '', 'docid' => 'doc1'], $result);
        $this->assertGreaterThan($size, $sent);
        $this->assertLessThan(8 * 1024 * 1024, $used);
    }

    /**
     * upload(): the locks are released after a failed upload, so the next one works.
     *
     * @return void
     */
    public function test_upload_releases_locks(): void {
        $blockid = $this->managed_block();
        $path = make_request_directory() . '/a.txt';
        file_put_contents($path, 'a');
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append(new Response(500));
        $mock->append(new Response(200, [], json_encode(['code' => 0, 'data' => [['id' => 'doc1']]])));
        $mock->append(new Response(200, [], json_encode(['code' => 0])));
        $this->assertFalse(manager::upload($blockid, $path, 'a.txt')['ok']);
        $this->assertTrue(manager::upload($blockid, $path, 'a.txt')['ok']);
    }

    /**
     * acquire_upload_locks(): one upload per user and a fixed number across the site, without waiting.
     *
     * @return void
     */
    public function test_upload_concurrency(): void {
        $this->resetAfterTest();
        $factory = \core\lock\lock_config::get_lock_factory('block_ragflowtutor_test');
        $acquire = function () use ($factory, &$locks): string {
            $locks = [];
            $method = new \ReflectionMethod(manager::class, 'acquire_upload_locks');
            return $method->invokeArgs(null, [$factory, &$locks]);
        };
        $held = [];
        for ($i = 0; $i < manager::MAX_SITE_UPLOADS; $i++) {
            $this->setUser($this->getDataGenerator()->create_user());
            $this->assertSame('', $acquire());
            $held[] = $locks;
            $this->assertSame('uploadbusy', $acquire(), 'a second upload of the same user');
            $this->assertSame([], $locks);
        }
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame('uploadbusysite', $acquire());
        $this->assertSame([], $locks);

        // A freed slot is usable again, also by the user just refused.
        foreach (array_shift($held) as $lock) {
            $lock->release();
        }
        $this->assertSame('', $acquire());
        $held[] = $locks;
        foreach (array_merge(...$held) as $lock) {
            $lock->release();
        }
    }

    /**
     * The marker file of a new knowledge base carries no personal data, course name or site address.
     *
     * @return void
     */
    public function test_seed_readme_is_neutral(): void {
        global $CFG, $DB, $USER;
        $blockid = $this->managed_block();
        $block = block_instance('ragflowtutor', $DB->get_record('block_instances', ['id' => $blockid]));
        $readme = (new \ReflectionMethod($block, 'build_seed_readme'))->invoke($block);
        $course = get_course($block->context->get_course_context()->instanceid);
        $this->assertStringContainsString((string) $blockid, $readme);
        $this->assertStringNotContainsString(fullname($USER), $readme);
        $this->assertStringNotContainsString($course->fullname, $readme);
        $this->assertStringNotContainsString($CFG->wwwroot, $readme);
    }

    /**
     * The plugin is compliant with Moodle's Privacy API.
     *
     * @return void
     */
    public function test_privacy_compliant(): void {
        $this->assertTrue((new \core_privacy\manager())->component_is_compliant('block_ragflowtutor'));
    }
}
