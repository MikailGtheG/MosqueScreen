"""Verbindet sich per VNC und gibt aus, wie viel vom Bild nicht schwarz oder grau ist: vnc_check.py ADRESSE PASSWORT"""
import socket
import struct
import subprocess
import sys

host, password = sys.argv[1:]
sock = socket.create_connection((host, 5900), timeout=30)


def read(count):
    data = bytearray()
    while len(data) < count:
        part = sock.recv(count - len(data))
        if not part:
            sys.exit("Verbindung getrennt")
        data += part
    return bytes(data)


read(12)
sock.sendall(b"RFB 003.008\n")
types = read(read(1)[0])
if 2 not in types:
    sys.exit(f"Kein Passwort verlangt: {list(types)}")
sock.sendall(b"\x02")
key = bytes(int(f"{byte:08b}"[::-1], 2) for byte in password.encode()[:8].ljust(8, b"\0"))
sock.sendall(subprocess.run(["openssl", "enc", "-des-ecb", "-nopad", "-provider", "legacy", "-provider", "default", "-K", key.hex()], input=read(16), capture_output=True, check=True).stdout)
if struct.unpack(">I", read(4))[0]:
    sys.exit("Passwort abgelehnt")
sock.sendall(b"\x01")
width, height = struct.unpack(">HH", read(4))
read(16)
read(struct.unpack(">I", read(4))[0])
sock.sendall(struct.pack(">BxHi", 2, 1, 0) + struct.pack(">BBHHHH", 3, 0, 0, 0, width, height))
blue = total = 0
while total < width * height:
    if read(1) != b"\0":
        continue
    read(1)
    for _ in range(struct.unpack(">H", read(2))[0]):
        _, _, w, h, encoding = struct.unpack(">HHHHi", read(12))
        pixels = read(w * h * 4)
        total += w * h
        blue += sum(pixels[i] > pixels[i + 2] + 20 for i in range(0, len(pixels), 4))
print(f"{width}x{height} {blue / total:.2f}")
