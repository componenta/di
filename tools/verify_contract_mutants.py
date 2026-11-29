"""Prove that contract regressions produce actual failing assertions, not crashes."""
import pathlib
import re
import shutil
import subprocess
import tempfile
import xml.etree.ElementTree as ET

ROOT = pathlib.Path(__file__).resolve().parents[1]
REQUEST_HANDLER = "src/Resolver/Attribute/Handler/RequestAttributeHandler.php"
REQUEST_TEST = "tests/Request/RequestCacheParityContractTest.php"

# Each change restores one plausible behavioral regression. The test name is
# deliberately selected; unrelated failing tests must not satisfy the control.
CASES = [
    (
        "missing request diagnostic",
        REQUEST_HANDLER,
        "'PSR-7 request is required for #[%s]'",
        "'PSR-7 request missing for #[%s]'",
        REQUEST_TEST,
        "warmed.request.extractor.plans",
        1,
    ),
    (
        "wrong underlying validation exception",
        REQUEST_HANDLER,
        """        $this->validationProvider->provide($typeName)?->validate(
            $data,
            new Context([ContextInterface::THROW_ON_FAILURE_ATTRIBUTE => true]),
        );""",
        """        try {
            $this->validationProvider->provide($typeName)?->validate(
                $data,
                new Context([ContextInterface::THROW_ON_FAILURE_ATTRIBUTE => true]),
            );
        } catch (\\RuntimeException $error) {
            throw new \\LogicException($error->getMessage(), previous: $error);
        }""",
        REQUEST_TEST,
        "warmed.mapping.plans.read",
        1,
    ),
    (
        "mixed rejects arbitrary non-null values",
        "src/Resolver/TypeHints.php",
        "'mixed' => true,",
        "'mixed' => false,",
        "tests/Parameter/ParameterTargetContractTest.php",
        "mixed.and.untyped.targets.accept",
        2,
    ),
    (
        "callable service retains referenced owners until after lookup",
        "src/CallableResolver.php",
        """            if (is_array($entry)) {
                $entry = CallableInspector::snapshot($entry);
            }
""",
        "",
        "tests/Callable/CallableInvocationSnapshotContractTest.php",
        "callable.services.release.replaced.reference.owners",
        2,
    ),
]


def run(workspace, test, pattern, expected_count):
    report = workspace / "contract-mutant-junit.xml"
    report.unlink(missing_ok=True)
    result = subprocess.run(
        ["php", "-d", "opcache.enable_cli=0", "vendor/bin/pest", test,
         "--colors=never", "--do-not-cache-result", "--order-by=random",
         "--random-order-seed=101", "--filter=" + pattern, "--log-junit=" + str(report)],
        cwd=workspace, capture_output=True, text=True, errors="replace", timeout=120,
    )
    if not report.is_file():
        raise RuntimeError("Missing test report:\n" + result.stdout + result.stderr)
    cases = list(ET.parse(report).getroot().iter("testcase"))
    keys = {(case.get("classname"), case.get("name")) for case in cases}
    if (len(cases) != expected_count or len(keys) != expected_count
            or any(not re.search(pattern, name or "") for _, name in keys)):
        raise RuntimeError("Unexpected selected test cases: " + repr(keys))
    if any(case.find("error") is not None or case.find("skipped") is not None for case in cases):
        raise RuntimeError("Test error or skip cannot prove the regression:\n" + result.stdout + result.stderr)
    failed = sum(case.find("failure") is not None for case in cases)
    if result.returncode == 0 and failed == 0:
        return "green", keys
    if result.returncode == 1 and failed > 0:
        return "red", keys
    raise RuntimeError("Unexpected test process result:\n" + result.stdout + result.stderr)


def main():
    with tempfile.TemporaryDirectory(prefix="di-contract-mutants-") as directory:
        workspace = pathlib.Path(directory) / "package"
        shutil.copytree(ROOT, workspace, ignore=shutil.ignore_patterns(
            ".git", ".comparison", ".reflection-candidate", ".phpunit.cache",
            ".phpstan.cache", ".temp", "__pycache__",
        ))
        for label, file, before, after, test, pattern, count in CASES:
            source = workspace / file
            original = source.read_bytes()
            text = original.decode("utf-8")
            if text.count(before) != 1:
                raise RuntimeError("Mutation anchor changed: " + label)
            green, keys = run(workspace, test, pattern, count)
            if green != "green":
                raise RuntimeError("Unmodified contract is not green: " + label)
            try:
                source.write_bytes(text.replace(before, after).encode("utf-8"))
                subprocess.run(["php", "-l", str(source)], cwd=workspace, check=True,
                               capture_output=True, timeout=15)
                red, mutated_keys = run(workspace, test, pattern, count)
                if red != "red" or mutated_keys != keys:
                    raise RuntimeError("Regression escaped: " + label)
            finally:
                source.write_bytes(original)
            restored, restored_keys = run(workspace, test, pattern, count)
            if restored != "green" or restored_keys != keys:
                raise RuntimeError("Restored contract is not green: " + label)
            print("GREEN / RED / GREEN: " + label, flush=True)


if __name__ == "__main__":
    main()
