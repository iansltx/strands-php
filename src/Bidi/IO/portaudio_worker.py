"""Local PortAudio callbacks and optional WebRTC microphone processing."""

import base64
from collections import deque
import json
import queue
import sys
import threading


class MicrophoneProcessor:
    def __init__(self, config):
        try:
            import numpy
            import pywebrtc_audio
        except ImportError as error:
            raise RuntimeError("Microphone processing requires numpy and pywebrtc-audio.") from error

        self.numpy = numpy
        self.input_rate = config["rate"]
        self.output_rate = config["outputRate"]
        self.echo = config["processor"]["echoCancellation"]
        self.engine = pywebrtc_audio.AudioProcessor(
            sample_rate=self.input_rate,
            num_channels=config["channels"],
            echo_cancellation=self.echo,
            noise_suppression=True,
            auto_gain_control=True,
            stream_delay_ms=config["processor"]["streamDelayMs"],
        )

    def process(self, microphone, speaker):
        np = self.numpy
        near = np.frombuffer(microphone, dtype=np.int16)
        if near.size == 0:
            return microphone
        far = None
        if self.echo:
            far = np.frombuffer(speaker, dtype=np.int16)
            if far.size and self.input_rate != self.output_rate:
                count = max(round(far.size * self.input_rate / self.output_rate), 1)
                far = np.interp(np.linspace(0, far.size - 1, count), np.arange(far.size), far).astype(np.int16)
            if far.size < near.size:
                far = np.pad(far, (0, near.size - far.size))
            far = far[:near.size]
        return self.engine.process(near, far).astype(np.int16).tobytes()


class PortAudioWorker:
    def __init__(self):
        self.module = None
        self.device = None
        self.streams = {}
        self.mutex = threading.Lock()
        self.writer = threading.Lock()
        self.capture = queue.Queue(maxsize=100)
        self.playback = deque()
        self.reference = deque(maxlen=100)
        self.pending_audio = bytearray()
        self.processor = None
        # Device callbacks never wait for the pipe to become writable.
        threading.Thread(target=self.write_capture, daemon=True).start()

    def send(self, message):
        with self.writer:
            print(json.dumps(message, separators=(",", ":")), flush=True)

    def write_capture(self):
        while True:
            source = self.capture
            try:
                frame = source.get(timeout=0.1)
            except queue.Empty:
                continue
            if frame is None:
                continue
            self.send(frame)

    def push_capture(self, frame):
        # PortAudio calls once per input stream. Drop the oldest data under backpressure.
        try:
            self.capture.put_nowait(frame)
        except queue.Full:
            try:
                self.capture.get_nowait()
            except queue.Empty:
                pass
            self.capture.put_nowait(frame)

    def open(self, config):
        direction = config["direction"]
        if direction in self.streams:
            raise RuntimeError("The audio stream is already open.")
        if self.device is None:
            try:
                import pyaudio
            except ImportError as error:
                raise RuntimeError("Device audio requires PyAudio and the PortAudio system library.") from error
            self.module = pyaudio
            self.device = pyaudio.PyAudio()
        processor = None
        if direction == "input" and config["processor"] is not None:
            processor = MicrophoneProcessor(config)
        options = {
            "rate": config["rate"],
            "channels": config["channels"],
            "format": self.module.paInt16,
            "frames_per_buffer": config["frames"],
            "start": False,
        }
        if direction == "input":
            previous = self.capture
            self.capture = queue.Queue(maxsize=config["bufferSize"])
            try:
                previous.put_nowait(None)
            except queue.Full:
                pass
            with self.mutex:
                self.processor = processor
                self.reference = deque(maxlen=config["bufferSize"])
            options.update(input=True, input_device_index=config["index"])
            options["stream_callback"] = self.input_callback(config["captureStream"])
        elif direction == "output":
            with self.mutex:
                self.playback = deque(maxlen=config["bufferSize"] or None)
            options.update(output=True, output_device_index=config["index"])
            options["stream_callback"] = self.output_callback(config["channels"])
        else:
            raise ValueError("Unknown audio direction.")
        stream = None
        try:
            stream = self.device.open(**options)
            stream.start_stream()
        except Exception:
            if stream is not None:
                stream.close()
            self.close(direction)
            raise
        self.streams[direction] = stream

    def input_callback(self, stream):
        def capture(samples, frames, time_info, status):
            try:
                with self.mutex:
                    processor = self.processor
                    reference = self.reference.popleft() if self.reference else b""
                if processor is not None:
                    samples = processor.process(samples, reference)
                self.push_capture({"type": "input", "stream": stream, "pcm": base64.b64encode(samples).decode("ascii")})
                return None, self.module.paContinue
            except Exception as error:
                self.push_capture({"type": "error", "stream": stream, "error": str(error)})
                return None, self.module.paAbort

        return capture

    def output_callback(self, channels):
        def play(samples, frames, time_info, status):
            length = frames * channels * 2
            with self.mutex:
                while len(self.pending_audio) < length and self.playback:
                    self.pending_audio.extend(self.playback.popleft())
                data = bytes(self.pending_audio[:length]).ljust(length, b"\0")
                del self.pending_audio[:length]
                if self.processor is not None and self.processor.echo:
                    self.reference.append(data)
            return data, self.module.paContinue

        return play

    def clear(self):
        with self.mutex:
            self.playback.clear()
            self.pending_audio.clear()
            self.reference.clear()

    def close(self, direction):
        stream = self.streams.pop(direction, None)
        if stream is not None:
            stream.close()
        if direction == "output":
            self.clear()
        else:
            with self.mutex:
                self.processor = None
                self.reference.clear()

    def dispatch(self, packet):
        operation = packet["operation"]
        if operation == "open":
            self.open(packet)
        elif operation == "close":
            self.close(packet["direction"])
        elif operation == "play":
            data = base64.b64decode(packet["pcm"], validate=True)
            with self.mutex:
                self.playback.append(data)
        elif operation == "clear":
            self.clear()
        else:
            raise ValueError("Unknown PortAudio operation.")

    def run(self):
        try:
            for line in sys.stdin.buffer:
                packet = json.loads(line)
                answer = {"id": packet["id"], "success": True}
                try:
                    self.dispatch(packet)
                except Exception as error:
                    answer.update(success=False, error=str(error))
                self.send(answer)
        finally:
            try:
                for direction in tuple(self.streams):
                    self.close(direction)
            finally:
                if self.device is not None:
                    self.device.terminate()


if __name__ == "__main__":
    PortAudioWorker().run()
