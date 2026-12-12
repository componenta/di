#!/usr/bin/env python3
"""Compare every DI mutation result against an independent full-source inventory."""

import argparse
from collections import Counter
import json
import math
from pathlib import Path
import sys


SHARD_COUNT = 8
MINIMUM_SCORE = 85
RAW_STATUSES = ('tested', 'untested', 'timeout', 'uncovered', 'none')
WORKER_FAILURE = 'worker_failure'
ARTIFACT_PREFIX = 'mutation-php-8.5-shard-'


def partition(inventory):
    files = inventory['files']
    if len(files) < SHARD_COUNT or not any(file['occurrences'] for file in files.values()):
        raise ValueError('Mutation inventory is empty or too small to partition.')
    if any(not path.startswith('src/') or not path.endswith('.php') or ',' in path for path in files):
        raise ValueError('Inventory contains an invalid source path.')

    groups = [[] for _ in range(SHARD_COUNT)]
    weights = [0] * SHARD_COUNT
    for path in sorted(files, key=lambda path: (-len(files[path]['occurrences']), path)):
        shard = min(range(SHARD_COUNT), key=lambda index: (weights[index], len(groups[index]), index))
        groups[shard].append(path)
        # Repeated occurrences contribute separately to the estimated load.
        weights[shard] += len(files[path]['occurrences'])
    return [sorted(paths) for paths in groups]


def occurrence(outcome):
    return (outcome['file'], outcome['line'], outcome['end_line'], outcome['mutator'], outcome['replacement_sha256'])


def verify_worker_retry(outcome):
    retry = outcome['worker_retry']
    if not isinstance(retry, dict) or retry.get('primary_result') not in ('tested', 'untested'):
        raise ValueError('Shard worker retry lacks an interrupted primary outcome.')
    primary = retry.get('primary_failure')
    if not isinstance(primary, dict) or primary.get('reason') not in (
        'shutdown_record_missing', 'completion_exit_mismatch', 'process_signaled'
    ):
        raise ValueError('Shard worker retry lacks a recognized primary failure.')

    failure = retry.get('failure')
    completion = retry.get('kernel_completion')
    if failure is not None:
        if (not isinstance(failure, dict) or not isinstance(failure.get('reason'), str)
                or outcome['result'] != WORKER_FAILURE or completion is not None):
            raise ValueError('Shard worker retry with a failure changed the outcome.')
        return

    result = retry.get('result')
    if result not in ('tested', 'untested') or result != outcome['result'] or not isinstance(completion, dict):
        raise ValueError('Shard worker retry lacks a verified test outcome.')
    tests_run = completion.get('tests_run')
    exit_code = completion.get('exit_code')
    if (type(tests_run) is not int or tests_run < 1 or type(exit_code) is not int
            or exit_code not in (0, 1, 2) or (exit_code == 0) != (result == 'untested')):
        raise ValueError('Shard worker retry has inconsistent test completion evidence.')


def verify_report(inventory, paths, report, revision, arguments=None):
    if arguments is None:
        arguments = ['tests/mutate.php', '--mutate', '--path=' + ','.join(paths), '--everything', '--compact', '--parallel']
    if (
        report['schema_version'] != 1
        or report['head'] != revision
        or report['arguments'] != arguments
        or report['php']['version'] != inventory['php_version']
        or report['php']['os'] != inventory['php_os']
        or report['tools'] != inventory['tools']
    ):
        raise ValueError('Shard revision, parameters or toolchain differ from the inventory.')

    expected_files = {
        path: {'sha256': inventory['files'][path]['sha256']}
        for path in paths if inventory['files'][path]['occurrences']
    }
    expected_occurrences = Counter(
        (path, *entry) for path in paths for entry in inventory['files'][path]['occurrences']
    )
    outcomes = report['outcomes']
    if report['files'] != expected_files or Counter(map(occurrence, outcomes)) != expected_occurrences:
        raise ValueError('Shard source or mutation occurrences differ from the inventory.')
    for outcome in outcomes:
        if 'worker_retry' in outcome:
            verify_worker_retry(outcome)

    statuses = Counter(outcome['result'] for outcome in outcomes)
    if statuses.keys() - {*RAW_STATUSES, WORKER_FAILURE}:
        raise ValueError('Shard reported an unknown mutation outcome.')

    raw = report['counts']
    if raw['total'] != len(outcomes) or sum(raw[status] for status in RAW_STATUSES) != raw['total']:
        raise ValueError('Shard mutation totals do not reconcile.')
    if any(type(raw[status]) is not int or raw[status] < statuses[status] for status in RAW_STATUSES):
        raise ValueError('Shard lost a raw mutation outcome.')
    if any(raw[status] != statuses[status] for status in ('uncovered', 'none')):
        raise ValueError('Shard reported an invalid worker result for a case without a worker.')

    failures = Counter(outcome['id'] for outcome in outcomes if outcome['result'] == WORKER_FAILURE)
    if Counter(report.get('worker_failures', [])) != failures:
        raise ValueError('Shard worker failures do not reconcile.')
    complete = not statuses['none'] and not statuses[WORKER_FAILURE]
    if report['complete'] is not complete:
        raise ValueError('Shard completion status disagrees with its outcomes.')
    if failures and report['pest_score'] is not None:
        raise ValueError('Shard with worker failures reported a Pest score.')
    confirmed_score = report['score_without_timeouts']
    if complete and outcomes:
        pest_score = report['pest_score']
        if (
            type(confirmed_score) not in (int, float)
            or not math.isclose(confirmed_score, 100 * statuses['tested'] / len(outcomes), abs_tol=1e-8)
            or type(pest_score) not in (int, float)
            or not math.isclose(pest_score, 100 * (statuses['tested'] + statuses['timeout']) / len(outcomes), abs_tol=1e-8)
        ):
            raise ValueError('Shard scores disagree with its completed outcomes.')
    elif confirmed_score is not None:
        raise ValueError('Incomplete or empty shard reported a confirmed score.')
    return statuses


def aggregate(inventory, directory, revision):
    totals = Counter()
    for shard, paths in enumerate(partition(inventory)):
        file = directory / (ARTIFACT_PREFIX + str(shard)) / 'mutation-report.json'
        try:
            statuses = verify_report(inventory, paths, json.loads(file.read_text(encoding='utf-8')), revision)
        except (OSError, ValueError, TypeError, KeyError) as error:
            raise ValueError(f'Shard {shard}: {error}') from error
        totals.update(statuses)

    return summarize(totals, revision)


def verify_full(inventory, report, revision):
    arguments = ['tests/mutate.php', '--mutate', '--path=src', '--everything',
                 f'--min={MINIMUM_SCORE}', '--compact', '--parallel']
    statuses = verify_report(inventory, sorted(inventory['files']), report, revision, arguments=arguments)
    return summarize(statuses, revision)


def summarize(totals, revision):
    total = sum(totals.values())
    if not total:
        raise ValueError('A verified mutation report must be nonempty.')
    confirmed = totals['tested']
    pest_detections = confirmed + totals['timeout']
    complete = not totals['none'] and not totals[WORKER_FAILURE]
    return {
        'revision': revision,
        'complete': complete,
        'total': total,
        'counts': {status: totals[status] for status in (*RAW_STATUSES, WORKER_FAILURE)},
        'pest_score': 100 * pest_detections / total if complete else None,
        'score_without_timeouts': 100 * confirmed / total if complete else None,
        'confirmed_ratio_diagnostic': 100 * confirmed / total,
        'required_detected': (MINIMUM_SCORE * total + 99) // 100,
    }


def require_confirmed_score(summary):
    if not summary['complete']:
        raise ValueError('The mutation run did not finish with verified worker outcomes.')
    if summary['counts']['tested'] < summary['required_detected']:
        raise ValueError(f'Mutation score without timeouts must be at least {MINIMUM_SCORE}%.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('inventory', type=Path)
    actions = parser.add_subparsers(dest='action', required=True)
    actions.add_parser('plan')
    paths = actions.add_parser('paths')
    paths.add_argument('shard', type=int)
    collect = actions.add_parser('aggregate')
    collect.add_argument('directory', type=Path)
    collect.add_argument('revision')
    collect.add_argument('summary', type=Path)
    full = actions.add_parser('verify-full')
    full.add_argument('report', type=Path)
    full.add_argument('revision')
    full.add_argument('summary', type=Path)
    args = parser.parse_args()
    inventory = json.loads(args.inventory.read_text(encoding='utf-8'))
    if args.action == 'plan':
        print(json.dumps({'shard': list(range(len(partition(inventory))))}, separators=(',', ':')))
    elif args.action == 'paths':
        if args.shard < 0 or args.shard >= SHARD_COUNT:
            raise ValueError('Invalid mutation shard.')
        print(','.join(partition(inventory)[args.shard]))
    else:
        if args.action == 'aggregate':
            summary = aggregate(inventory, args.directory, args.revision)
        else:
            report = json.loads(args.report.read_text(encoding='utf-8'))
            summary = verify_full(inventory, report, args.revision)
        contents = json.dumps(summary, indent=2) + '\n'
        args.summary.write_text(contents, encoding='utf-8')
        print(contents, end='')
        require_confirmed_score(summary)
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, TypeError, KeyError) as error:
        sys.exit(str(error))
