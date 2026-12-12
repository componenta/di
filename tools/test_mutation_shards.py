from collections import Counter
import copy
import unittest

from mutation_shards import partition, require_confirmed_score, verify_full, verify_report


class MutationShardTest(unittest.TestCase):
    def setUp(self):
        self.path = 'src/Value.php'
        self.revision = 'abcdef'
        self.replacement = 'e' * 64
        self.occurrence = [3, 5, 'Mutator', self.replacement]
        self.inventory = {
            'files': {self.path: {'sha256': 'a' * 64, 'occurrences': [self.occurrence] * 2}},
            'php_version': '8.5.13',
            'php_os': 'Linux',
            'tools': {'pestphp/pest-plugin-mutate': 'v4.0.1'},
        }
        outcome = {
            'file': self.path, 'id': 'id', 'line': 3, 'end_line': 5, 'mutator': 'Mutator',
            'replacement_sha256': self.replacement, 'result': 'tested',
        }
        self.report = {
            'schema_version': 1,
            'head': self.revision,
            'arguments': ['tests/mutate.php', '--mutate', '--path=' + self.path, '--everything', '--compact', '--parallel'],
            'php': {'version': self.inventory['php_version'], 'os': self.inventory['php_os']},
            'tools': self.inventory['tools'],
            'files': {self.path: {'sha256': 'a' * 64}},
            'counts': {'total': 2, 'tested': 1, 'timeout': 1, 'untested': 0, 'uncovered': 0, 'none': 0},
            'outcomes': [outcome, {**outcome, 'result': 'timeout'}],
            'complete': True,
            'pest_score': 100,
            'score_without_timeouts': 50,
        }

    def verify(self, report):
        return verify_report(self.inventory, [self.path], report, self.revision)

    def test_partition_assigns_each_file_once_including_files_without_mutations(self):
        files = {
            f'src/File{index}.php': {'occurrences': [self.occurrence] * index}
            for index in range(10)
        }

        groups = partition({'files': files})

        self.assertTrue(all(groups))
        self.assertEqual(Counter(path for group in groups for path in group), Counter(files.keys()))

    def test_counts_duplicate_occurrences_and_excludes_timeouts_from_confirmed_score(self):
        self.assertEqual(self.verify(self.report), Counter(tested=1, timeout=1))

        report = copy.deepcopy(self.report)
        report['outcomes'][1]['replacement_sha256'] = 'f' * 64
        with self.assertRaisesRegex(ValueError, 'occurrences'):
            self.verify(report)

        report = copy.deepcopy(self.report)
        report['score_without_timeouts'] = 100
        with self.assertRaisesRegex(ValueError, 'scores'):
            self.verify(report)

    def test_keeps_a_failed_worker_out_of_verified_detections(self):
        report = copy.deepcopy(self.report)
        report['outcomes'][0]['result'] = 'worker_failure'
        report.update(complete=False, score_without_timeouts=None, pest_score=None, worker_failures=['id'])

        self.assertEqual(self.verify(report), Counter(worker_failure=1, timeout=1))

        for changes, reason in (
            ({'complete': True}, 'completion'),
            ({'worker_failures': ['other']}, 'worker failures'),
            ({'score_without_timeouts': 50}, 'confirmed score'),
            ({'pest_score': 100}, 'Pest score'),
            ({'pest_score': 0}, 'Pest score'),
        ):
            with self.subTest(changes=changes):
                with self.assertRaisesRegex(ValueError, reason):
                    self.verify({**report, **changes})

    def test_requires_a_completed_test_run_for_a_recovered_worker(self):
        report = copy.deepcopy(self.report)
        retry = {
            'primary_result': 'tested',
            'primary_failure': {'reason': 'shutdown_record_missing', 'exit_code': 2, 'signal': None},
            'result': 'tested',
            'failure': None,
            'kernel_completion': {'tests_run': 1, 'exit_code': 1},
        }
        report['outcomes'][0]['worker_retry'] = retry
        self.assertEqual(self.verify(report), Counter(tested=1, timeout=1))

        for invalid in (
            {'primary_result': 'timeout'},
            {'failure': {'reason': 'retry_timeout'}},
            {'kernel_completion': {'tests_run': 0, 'exit_code': 1}},
            {'kernel_completion': {'tests_run': 1, 'exit_code': 0}},
        ):
            with self.subTest(invalid=invalid):
                report['outcomes'][0]['worker_retry'] = {**retry, **invalid}
                with self.assertRaisesRegex(ValueError, 'retry'):
                    self.verify(report)

    def test_release_checks_the_full_inventory_and_the_same_confirmed_threshold(self):
        report = copy.deepcopy(self.report)
        report['arguments'] = ['tests/mutate.php', '--mutate', '--path=src', '--everything',
                               '--min=85', '--compact', '--parallel']
        self.inventory['files'][self.path]['occurrences'] *= 10
        tested, timeout = report['outcomes']
        report['outcomes'] = [tested] * 16 + [timeout] * 4
        report['counts'].update(total=20, tested=16, timeout=4)
        report['score_without_timeouts'] = 80

        summary = verify_full(self.inventory, report, self.revision)
        self.assertEqual(summary['pest_score'], 100)
        with self.assertRaisesRegex(ValueError, 'at least 85%'):
            require_confirmed_score(summary)

        report['outcomes'][16] = tested
        report['counts'].update(tested=17, timeout=3)
        report['score_without_timeouts'] = 85
        require_confirmed_score(verify_full(self.inventory, report, self.revision))

        report['outcomes'].pop()
        with self.assertRaisesRegex(ValueError, 'occurrences'):
            verify_full(self.inventory, report, self.revision)
