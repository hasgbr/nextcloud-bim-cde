#!/usr/bin/env python3
"""Gera as fixtures de teste do projeto (modelos IFC e prancha PDF) de forma DETERMINÍSTICA.

Os arquivos gerados são originais deste projeto (dados fictícios) e ficam sob CC0-1.0
(ver tests/fixtures/SOURCES.md). Rodar de novo produz bytes idênticos.

Requisitos (somente desenvolvimento): ifcopenshell e reportlab, instalados no venv de dev:
    python3 -m venv /opt/bimcde-dev/venv
    /opt/bimcde-dev/venv/bin/pip install ifcopenshell reportlab
Uso:
    /opt/bimcde-dev/venv/bin/python dev/tools/gen-fixtures.py [--out tests/fixtures]
"""
from __future__ import annotations

import argparse
import math
import os
import random
import uuid

import ifcopenshell
import ifcopenshell.api
import ifcopenshell.guid
import numpy as np

TIMESTAMP = "2026-01-01T00:00:00"
PROJECT = "Obra Exemplo"
SITE = "Terreno Exemplo"
BUILDING = "Edificio Exemplo"

_rng = random.Random()


def _seeded_guid() -> str:
    """GlobalId determinístico (substitui ifcopenshell.guid.new durante a geração)."""
    return ifcopenshell.guid.compress(uuid.UUID(int=_rng.getrandbits(128), version=4).hex)


ifcopenshell.guid.new = _seeded_guid  # type: ignore[assignment]

# Datas do OwnerHistory (IFC2X3) fixas: a API usa time.time().
import types  # noqa: E402

import importlib  # noqa: E402
import sys  # noqa: E402

import ifcopenshell.api.owner.settings as owner_settings  # noqa: E402

# O pacote reexporta as funções com o mesmo nome do módulo; pegar os MÓDULOS em sys.modules.
importlib.import_module("ifcopenshell.api.owner.create_owner_history")
importlib.import_module("ifcopenshell.api.owner.update_owner_history")
_coh = sys.modules["ifcopenshell.api.owner.create_owner_history"]
_uoh = sys.modules["ifcopenshell.api.owner.update_owner_history"]

_fixed_time = types.SimpleNamespace(time=lambda: 1767225600)  # 2026-01-01T00:00:00Z
_coh.time = _fixed_time  # type: ignore[attr-defined]
_uoh.time = _fixed_time  # type: ignore[attr-defined]


def run(cmd: str, model, **kw):
    return ifcopenshell.api.run(cmd, model, **kw)


def placement(model, product, x=0.0, y=0.0, z=0.0, rot_deg=0.0):
    m = np.eye(4)
    r = math.radians(rot_deg)
    m[0, 0], m[0, 1], m[1, 0], m[1, 1] = math.cos(r), -math.sin(r), math.sin(r), math.cos(r)
    m[:3, 3] = (x, y, z)
    run("geometry.edit_object_placement", model, product=product, matrix=m)


def skeleton(schema: str, seed: int, storeys: int):
    """Projeto + unidades + contexto + Site/Building/Storeys. Retorna (model, body_ctx, [storeys])."""
    _rng.seed(seed)
    model = ifcopenshell.file(schema=schema)
    if schema == "IFC2X3":
        # IFC2X3 exige OwnerHistory em todo IfcRoot: pessoa/organização/aplicação fictícias.
        person = model.createIfcPerson(None, "Exemplo", "Autor")
        org = model.createIfcOrganization(None, "Organizacao Exemplo")
        pando = model.createIfcPersonAndOrganization(person, org)
        app = model.createIfcApplication(org, "0.0.1", "bimcde gen-fixtures", "bimcde")
        owner_settings.get_user = lambda f: pando
        owner_settings.get_application = lambda f: app
    else:
        # Sem isto, as entidades do modelo IFC2X3 anterior "vazariam" para este arquivo.
        owner_settings.get_user = lambda f: None
        owner_settings.get_application = lambda f: None
    project = run("root.create_entity", model, ifc_class="IfcProject", name=PROJECT)
    run("unit.assign_unit", model)
    ctx = run("context.add_context", model, context_type="Model")
    body = run("context.add_context", model, context_type="Model", context_identifier="Body",
               target_view="MODEL_VIEW", parent=ctx)
    site = run("root.create_entity", model, ifc_class="IfcSite", name=SITE)
    building = run("root.create_entity", model, ifc_class="IfcBuilding", name=BUILDING)
    run("aggregate.assign_object", model, products=[site], relating_object=project)
    run("aggregate.assign_object", model, products=[building], relating_object=site)
    levels = []
    for i in range(storeys):
        st = run("root.create_entity", model, ifc_class="IfcBuildingStorey", name=f"Pavimento {i}")
        st.Elevation = 3.0 * i
        placement(model, st, z=3.0 * i)
        run("aggregate.assign_object", model, products=[st], relating_object=building)
        levels.append(st)
    return model, body, levels


def put(model, body, storey, ifc_class, name, rep, x=0.0, y=0.0, z=0.0, rot=0.0, predefined=None):
    el = run("root.create_entity", model, ifc_class=ifc_class, name=name, predefined_type=predefined)
    run("spatial.assign_container", model, products=[el], relating_structure=storey)
    placement(model, el, x, y, z, rot)
    run("geometry.assign_representation", model, product=el, representation=rep)
    return el


def pset(model, el, name, props):
    p = run("pset.add_pset", model, product=el, name=name)
    run("pset.edit_pset", model, pset=p, properties=props)


def box_mesh(model, body, dx, dy, dz):
    v = [(0, 0, 0), (dx, 0, 0), (dx, dy, 0), (0, dy, 0), (0, 0, dz), (dx, 0, dz), (dx, dy, dz), (0, dy, dz)]
    f = [[0, 3, 2, 1], [4, 5, 6, 7], [0, 1, 5, 4], [1, 2, 6, 5], [2, 3, 7, 6], [3, 0, 4, 7]]
    return run("geometry.add_mesh_representation", model, context=body, vertices=[v], faces=[f])


def model_arq(schema: str):
    """Arquitetura: 2 pavimentos 10 x 8 m, 4 paredes + laje por pavimento."""
    model, body, levels = skeleton(schema, 101, 2)
    wall_class = "IfcWallStandardCase" if schema == "IFC2X3" else "IfcWall"
    for i, st in enumerate(levels):
        z = 3.0 * i
        for n, (x, y, length, rot) in enumerate([(0, 0, 10, 0), (10, 0, 8, 90), (10, 8, 10, 180), (0, 8, 8, 270)]):
            rep = run("geometry.add_wall_representation", model, context=body, length=length, height=3.0, thickness=0.15)
            w = put(model, body, st, wall_class, f"Parede P{i}-{n + 1}", rep, x, y, z, rot)
            pset(model, w, "Pset_WallCommon", {"IsExternal": True, "LoadBearing": False, "Reference": f"PAR-{i}{n + 1}"})
        rep = run("geometry.add_slab_representation", model, context=body, depth=0.12,
                  polyline=[(0.0, 0.0), (10.0, 0.0), (10.0, 8.0), (0.0, 8.0)])
        put(model, body, st, "IfcSlab", f"Piso P{i}", rep, 0, 0, z - 0.12, predefined="FLOOR")
    return model


def model_est(schema: str):
    """Estrutura: pilares 20x20 cm nos cantos e no meio, 2 pavimentos."""
    model, body, levels = skeleton(schema, 202, 2)
    profile = model.create_entity("IfcRectangleProfileDef", ProfileType="AREA", ProfileName="P20x20", XDim=0.2, YDim=0.2)
    for i, st in enumerate(levels):
        z = 3.0 * i
        for n, (x, y) in enumerate([(0.1, 0.1), (9.9, 0.1), (9.9, 7.9), (0.1, 7.9), (5.0, 4.0)]):
            rep = run("geometry.add_profile_representation", model, context=body, profile=profile, depth=2.88)
            c = put(model, body, st, "IfcColumn", f"Pilar P{i}-{n + 1}", rep, x, y, z)
            pset(model, c, "Pset_ColumnCommon", {"LoadBearing": True, "Reference": f"PIL-{i}{n + 1}"})
    return model


def model_ele(schema: str):
    """Elétrica: luminárias (caixas) no teto e um quadro de distribuição."""
    model, body, levels = skeleton(schema, 303, 2)
    for i, st in enumerate(levels):
        z = 3.0 * i + 2.85
        for n, (x, y) in enumerate([(2.5, 2.0), (7.5, 2.0), (2.5, 6.0), (7.5, 6.0)]):
            put(model, body, st, "IfcLightFixture", f"Luminaria P{i}-{n + 1}", box_mesh(model, body, 0.6, 0.6, 0.1), x, y, z)
        put(model, body, st, "IfcElectricDistributionBoard" if schema != "IFC2X3" else "IfcFlowController",
            f"Quadro QD-{i}", box_mesh(model, body, 0.5, 0.15, 0.7), 0.2, 0.2, 3.0 * i + 1.2)
    return model


def write_ifc(model, path: str):
    hdr = model.header
    hdr.file_name.name = os.path.basename(path)
    hdr.file_name.time_stamp = TIMESTAMP
    hdr.file_name.author = ("Autor Exemplo",)
    hdr.file_name.organization = ("Organizacao Exemplo",)
    hdr.file_name.preprocessor_version = "bimcde gen-fixtures"
    hdr.file_name.originating_system = "bimcde gen-fixtures"
    hdr.file_name.authorization = "Nenhuma"
    model.write(path)


def write_pdf(path: str, revision: int = 1):
    """Prancha A3 paisagem com 2 páginas (planta e corte esquemáticos) e carimbo fictício.

    `revision=2` desloca a parede divisória e acrescenta uma sala: serve à comparação de revisões.
    """
    from reportlab.lib.pagesizes import A3, landscape
    from reportlab.lib.units import mm
    from reportlab.pdfgen import canvas

    w, h = landscape(A3)
    c = canvas.Canvas(path, pagesize=(w, h), invariant=1)
    c.setTitle("Prancha Exemplo ARQ")
    c.setAuthor("Autor Exemplo")
    c.setCreator("bimcde gen-fixtures")
    pages = [
        ("PLANTA BAIXA - PAVIMENTO TERREO", "OBR1-ARQ-ZZ-00-DR-A-0001"),
        ("CORTE AA", "OBR1-ARQ-ZZ-ZZ-DR-A-0002"),
    ]
    for idx, (title, code) in enumerate(pages, start=1):
        c.setLineWidth(1.2)
        c.rect(10 * mm, 10 * mm, w - 20 * mm, h - 20 * mm)
        ox, oy, s = 60 * mm, 60 * mm, 22 * mm  # escala gráfica: 1 m = 22 mm
        if idx == 1:
            c.setLineWidth(3)
            c.rect(ox, oy, 10 * s, 8 * s)
            c.setLineWidth(0.8)
            wall = 5 if revision == 1 else 6.5
            c.line(ox + wall * s, oy, ox + wall * s, oy + 8 * s)
            c.setFont("Helvetica", 12)
            c.drawString(ox + 1.5 * s, oy + 4 * s, "SALA 01")
            c.drawString(ox + (wall + 1.5) * s, oy + 4 * s, "SALA 02")
            if revision == 2:
                c.line(ox + wall * s, oy + 3 * s, ox + 10 * s, oy + 3 * s)
                c.drawString(ox + (wall + 1.5) * s, oy + 1.5 * s, "SALA 03")
        else:
            c.setLineWidth(2)
            for lvl in range(2):
                c.rect(ox, oy + lvl * 3 * s, 10 * s, 0.12 * s, fill=1)
            c.rect(ox, oy, 10 * s, 6 * s)
            c.setFont("Helvetica", 12)
            c.drawString(ox + 10.3 * s, oy + 3 * s, "+3,00")
            c.drawString(ox + 10.3 * s, oy, "+0,00")
        # carimbo
        bx, by = w - 190 * mm, 10 * mm
        c.setLineWidth(1)
        c.rect(bx, by, 180 * mm, 45 * mm)
        c.setFont("Helvetica-Bold", 14)
        c.drawString(bx + 5 * mm, by + 35 * mm, "OBRA EXEMPLO")
        c.setFont("Helvetica", 11)
        c.drawString(bx + 5 * mm, by + 27 * mm, title)
        c.drawString(bx + 5 * mm, by + 19 * mm, f"Documento: {code}")
        c.drawString(bx + 5 * mm, by + 11 * mm, f"Folha {idx}/2  -  Escala grafica")
        c.drawString(bx + 5 * mm, by + 3 * mm, "Dados ficticios para testes - CC0-1.0")
        c.showPage()
    c.save()


def write_png(path: str):
    """Imagem 800x500 com planta esquemática (para o modo imagem do visualizador)."""
    from PIL import Image, ImageDraw

    img = Image.new("RGB", (800, 500), "white")
    d = ImageDraw.Draw(img)
    d.rectangle((60, 60, 740, 440), outline="black", width=6)
    d.line((400, 60, 400, 440), fill="black", width=3)
    d.text((200, 240), "SALA 01", fill="black")
    d.text((560, 240), "SALA 02", fill="black")
    img.save(path, "PNG", optimize=False)


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--out", default=os.path.join(os.path.dirname(__file__), "..", "..", "tests", "fixtures"))
    out = os.path.abspath(ap.parse_args().out)
    os.makedirs(os.path.join(out, "ifc"), exist_ok=True)
    os.makedirs(os.path.join(out, "pdf"), exist_ok=True)
    jobs = [
        ("OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc", model_arq, "IFC4"),
        ("OBR1-EST-ZZ-ZZ-M3-S-0001.ifc", model_est, "IFC4"),
        ("OBR1-ELE-ZZ-ZZ-M3-E-0001.ifc", model_ele, "IFC4"),
        ("schema-ifc2x3.ifc", model_arq, "IFC2X3"),
        ("schema-ifc4x3.ifc", model_arq, "IFC4X3_ADD2"),
    ]
    for name, fn, schema in jobs:
        path = os.path.join(out, "ifc", name)
        write_ifc(fn(schema), path)
        print(f"{path}  {os.path.getsize(path)} bytes")
    pdf = os.path.join(out, "pdf", "OBR1-ARQ-ZZ-00-DR-A-0001.pdf")
    write_pdf(pdf)
    print(f"{pdf}  {os.path.getsize(pdf)} bytes")
    pdf2 = os.path.join(out, "pdf", "OBR1-ARQ-ZZ-00-DR-A-0001-rev2.pdf")
    write_pdf(pdf2, revision=2)
    print(f"{pdf2}  {os.path.getsize(pdf2)} bytes")
    os.makedirs(os.path.join(out, "img"), exist_ok=True)
    png = os.path.join(out, "img", "OBR1-ARQ-ZZ-00-DR-A-0003.png")
    write_png(png)
    print(f"{png}  {os.path.getsize(png)} bytes")


if __name__ == "__main__":
    main()
