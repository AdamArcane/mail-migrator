FROM gilleslamiral/imapsync@sha256:ece980cb0fd2806369975d2989a3e8d9fbf28d632cdd45a05961a1e511612ed5
USER root
RUN apt-get update \
    && apt-get install -y --no-install-recommends socat python3 \
    && rm -rf /var/lib/apt/lists/*
COPY worker/runtime.py worker/transfer-service.py /opt/arcane/
COPY worker/build-batched-imapsync.py worker/imap-batch.pl /opt/arcane/
COPY third_party/imapsync/imapsync /opt/arcane/imapsync-upstream
RUN python3 /opt/arcane/build-batched-imapsync.py /opt/arcane/imapsync-upstream \
    /opt/arcane/imap-batch.pl /opt/arcane/imapsync-batch
ENV ARCANE_WORKER_ROOT=/run/arcane-transfers
USER 33:33
ENTRYPOINT ["python3", "/opt/arcane/transfer-service.py"]
