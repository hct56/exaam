FROM python:3.13-alpine

WORKDIR /app
COPY --chown=65534:65534 alert_sink.py ./

USER 65534:65534

EXPOSE 8080

CMD ["python", "-u", "/app/alert_sink.py"]
