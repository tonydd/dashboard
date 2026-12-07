# Émulation locale du research-middleware (stack de test compose.llm.yml).
# Image volontairement minimale : FastAPI + httpx, aucun accès réseau requis au build.
FROM python:3.12-slim

RUN pip install --no-cache-dir \
    fastapi==0.115.* \
    httpx==0.28.* \
    uvicorn==0.34.*

WORKDIR /app
COPY middleware_stub.py .

EXPOSE 8090
CMD ["python", "middleware_stub.py"]
