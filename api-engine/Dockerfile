# The FastAPI streaming engine.

# --- build: compile wheels with the toolchain, which the runtime image lacks.
FROM python:3.12-slim AS build
RUN apt-get update && apt-get install -y --no-install-recommends gcc \
    && rm -rf /var/lib/apt/lists/*
RUN python -m venv /opt/venv
ENV PATH="/opt/venv/bin:$PATH"
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

# --- runtime
FROM python:3.12-slim
ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PATH="/opt/venv/bin:$PATH" \
    APP_ENV=production

RUN apt-get update && apt-get install -y --no-install-recommends curl \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --uid 10001 engine

COPY --from=build /opt/venv /opt/venv
WORKDIR /app
COPY --chown=engine:engine . .
USER engine

EXPOSE 8000

HEALTHCHECK --interval=15s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8000/health || exit 1

# One worker. The engine is async and the GPU is the bottleneck, and the
# indexing queue and the rate limits live in the process: two workers would
# each resume the same unfinished sources and count requests apart. Scale by
# giving the model servers more GPUs, not the engine more processes.
# --proxy-headers lets the rate limits see the visitor's address behind the
# reverse proxy; narrow --forwarded-allow-ips to the proxy's address.
CMD ["uvicorn", "main:app", "--host", "0.0.0.0", "--port", "8000", \
     "--proxy-headers", "--forwarded-allow-ips", "*"]
