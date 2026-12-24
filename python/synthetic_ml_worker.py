"""Deterministic synthetic ML benchmark worker (zero binary models committed).

Runs synthetic compute workloads on CPU and (when installed) OpenVINO CPU/iGPU/dGPU/NPU,
labeling provenance='measured' and accurate os_env ('windows', 'wsl2', or 'linux-native').
"""
from __future__ import annotations

import json
import os
import platform
import re
import sys
import time
from pathlib import Path
from typing import Any


def detect_os_env() -> str:
    sys_name = platform.system().lower()
    if sys_name == "windows":
        return "windows"
    if sys_name == "darwin":
        return "macos"
    if sys_name == "linux":
        try:
            if "microsoft" in Path("/proc/version").read_text(encoding="utf-8", errors="ignore").lower():
                return "wsl2"
        except OSError:
            pass
        return "linux-native"
    return "unknown"


def _sanitize_str(text: str) -> str:
    text = re.sub(r"\b(?:[0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}\b", "[REDACTED_MAC]", text)
    text = re.sub(r"\b(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\b", "[REDACTED_IP]", text)
    text = re.sub(r"(?i)([A-Z]:\\Users\\)[^\\/\s\"']+", r"\1[REDACTED_USER]", text)
    text = re.sub(r"(/(?:home|Users)/)[^/\s\"']+", r"\1[REDACTED_USER]", text)
    return text


def _percentile(sorted_vals: list[float], q: float) -> float:
    if not sorted_vals:
        return 0.0
    idx = min(len(sorted_vals) - 1, max(0, int((len(sorted_vals) - 1) * q)))
    return sorted_vals[idx]


def _summarize(samples: list[float]) -> dict[str, Any]:
    s = sorted(samples)
    p50 = _percentile(s, 0.50)
    p95 = _percentile(s, 0.95)
    p99 = _percentile(s, 0.99)
    return {
        "count": len(s),
        "mean_ms": round(sum(s) / len(s), 3) if s else 0.0,
        "p50_ms": round(p50, 3),
        "p95_ms": round(p95, 3),
        "p99_ms": round(p99, 3),
        "jitter_ms": round(max(0.0, p95 - p50), 3),
    }


def _build_synthetic_matmul_model(dim: int) -> Any:
    import numpy as np  # type: ignore
    import openvino as ov  # type: ignore
    from openvino import opset13  # type: ignore

    rng = np.random.default_rng(42)
    w1 = rng.normal(0, 0.05, (dim, dim)).astype(np.float32)
    w2 = rng.normal(0, 0.05, (dim, dim)).astype(np.float32)
    inp = opset13.parameter([1, dim], ov.Type.f32, name="input")
    h1 = opset13.relu(opset13.matmul(inp, opset13.constant(w1), False, False))
    out = opset13.matmul(h1, opset13.constant(w2), False, False)
    return ov.Model([out], [inp], "rigmesh_synthetic_mlp")


def run_benchmark(iterations: int = 25, dim: int = 512) -> dict[str, Any]:
    os_env = detect_os_env()
    devices_out: list[dict[str, Any]] = []
    openvino_version: str | None = None

    # Always run pure-Python CPU control microbenchmark (works even without numpy/openvino)
    py_samples: list[float] = []
    for _ in range(max(5, min(iterations, 20))):
        t0 = time.perf_counter()
        acc = 0.0
        for i in range(1, 30000):
            acc += (i * 0.0001) ** 0.5
        if acc < 0:
            break
        py_samples.append((time.perf_counter() - t0) * 1000.0)

    devices_out.append(
        {
            "id": "CPU.py",
            "kind": "cpu",
            "name": f"Python CPU baseline ({platform.machine()}, {os.cpu_count()} logical cores)",
            "backend": "python-stdlib",
            "provenance": "measured",
            "os_env": os_env,
            "cold_start_ms": 0.0,
            "latency": _summarize(py_samples),
            "accuracy_vs_cpu": {"passed": True, "max_abs_error": 0.0},
        }
    )

    try:
        import numpy as np  # type: ignore
        import openvino as ov  # type: ignore

        openvino_version = str(ov.__version__)
        core = ov.Core()
        model = _build_synthetic_matmul_model(dim)
        x = np.random.default_rng(7).normal(0, 1.0, (1, dim)).astype(np.float32)
        cpu_ref: np.ndarray | None = None

        for dev_id in core.available_devices:
            try:
                name = _sanitize_str(str(core.get_property(dev_id, "FULL_DEVICE_NAME")))
            except Exception:
                name = str(dev_id)

            prefix = str(dev_id).split(".")[0].upper()
            kind = "npu" if prefix == "NPU" else "cpu" if prefix == "CPU" else "dgpu"
            if prefix == "GPU":
                try:
                    dt = str(core.get_property(dev_id, "DEVICE_TYPE")).upper()
                    kind = "igpu" if "INTEGRATED" in dt else "dgpu"
                except Exception:
                    pass

            try:
                t_compile = time.perf_counter()
                compiled = core.compile_model(model, dev_id, {"PERFORMANCE_HINT": "LATENCY"})
                req = compiled.create_infer_request()
                cold_start_ms = (time.perf_counter() - t_compile) * 1000.0

                for _ in range(5):
                    req.infer([x])

                samples: list[float] = []
                out_vec = None
                for _ in range(iterations):
                    t0 = time.perf_counter()
                    res = req.infer([x])
                    samples.append((time.perf_counter() - t0) * 1000.0)
                    out_vec = np.array(res[compiled.outputs[0]], dtype=np.float32)

                if prefix == "CPU" and out_vec is not None:
                    cpu_ref = out_vec

                accuracy: dict[str, Any] = {"passed": None, "max_abs_error": None}
                if cpu_ref is not None and out_vec is not None:
                    max_err = float(np.max(np.abs(out_vec - cpu_ref)))
                    accuracy = {"passed": bool(np.isfinite(max_err) and max_err <= 0.1), "max_abs_error": round(max_err, 6)}

                devices_out.append(
                    {
                        "id": str(dev_id),
                        "kind": kind,
                        "name": name,
                        "backend": "openvino",
                        "provenance": "measured",
                        "os_env": os_env,
                        "cold_start_ms": round(cold_start_ms, 2),
                        "latency": _summarize(samples),
                        "accuracy_vs_cpu": accuracy,
                    }
                )
            except Exception as exc:
                devices_out.append(
                    {
                        "id": str(dev_id),
                        "kind": kind,
                        "name": name,
                        "backend": "openvino",
                        "provenance": "untested",
                        "os_env": os_env,
                        "error": _sanitize_str(str(exc).splitlines()[0][:180]),
                    }
                )
    except Exception:
        pass

    unavailable: list[str] = []
    if os_env == "wsl2":
        if not Path("/dev/accel").exists():
            unavailable.append("npu (/dev/accel absent in WSL2)")
        if not Path("/sys/class/ieee80211").exists():
            unavailable.append("wifi (/sys/class/ieee80211 absent in WSL2)")
        if not Path("/sys/class/bluetooth").exists():
            unavailable.append("bluetooth (/sys/class/bluetooth absent in WSL2)")

    return {
        "schema": "rigmesh.bench.ml_worker.v1",
        "provenance": "measured",
        "os_env": os_env,
        "python_version": platform.python_version(),
        "openvino_version": openvino_version,
        "workload": f"synthetic_mlp_dim{dim}_2layer",
        "iterations": iterations,
        "unavailable_subsystems": unavailable,
        "devices": devices_out,
    }


if __name__ == "__main__":
    iters = int(os.environ.get("RIGMESH_BENCH_ITERS", "25"))
    dim = int(os.environ.get("RIGMESH_BENCH_DIM", "512"))
    print(json.dumps(run_benchmark(iters, dim), indent=2))
