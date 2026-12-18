---
paths:
  - 'app/Actions/Forecasting/**'
---

# Forecasting

## The LSTM runs on Keras 3 with PyTorch on production: its CPU has no AVX
The production VM's CPU ("QEMU Virtual CPU", flags stop at SSE3) has no AVX, so every TensorFlow wheel dies on import with "Illegal instruction" (checked Dec 18, 2026 with TF 2.22). ml/forecast.py is plain Keras 3 and picks KERAS_BACKEND itself: tensorflow when installed (dev machines, ml/requirements.txt), else torch. Production's ml/.venv holds torch (CPU wheel) + keras + numpy + pandas from ml/requirements-torch.txt; never pip-install tensorflow there. The admin "Demand forecast" page (admin.forecast) starts runs through StartDemandForecast, which queues RunDemandForecast and marks RunDemandForecast::RUNNING_KEY in the cache until it ends. Tests never start Python: set carhub.forecasting.python to a missing path (seasonal fallback), or Process::fake a callback that writes storage ml/forecast.json. An empty FORECAST_PYTHON= in .env falls back to ml/.venv/bin/python.
