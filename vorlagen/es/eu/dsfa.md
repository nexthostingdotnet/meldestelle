# Evaluación de impacto relativa a la protección de datos (esquema, art. 35 RGPD): servicio interno de comunicaciones

Versión general conforme a la Directiva (UE) 2019/1937 – no adaptada al derecho nacional.

{{organisation}} · Fecha: {{datum}} · Ordenamiento jurídico: {{rechtsordnung}}

Este esquema debe ser revisado y completado por la organización y acordado con el delegado de protección de datos. No sustituye una valoración propia.

## 1. Descripción del tratamiento
- Finalidad: recepción y tramitación de comunicaciones conforme a la Directiva (UE) 2019/1937 a través de {{kanal_adresse}}.
- Interesados: informantes, personas mencionadas, tramitadores.
- Datos: contenido de la comunicación, adjuntos, datos de contacto voluntarios, número de caso; posiblemente categorías especiales conforme al art. 9 RGPD.
- Función responsable: {{stelle}}. Regla de supresión: {{loeschfrist}}

## 2. Descripción técnica (rellenada de antemano)
- La aplicación funciona en la instalación Nextcloud existente de {{organisation}}.
- Las comunicaciones y los adjuntos se almacenan cifrados.
- Claves: lugar de custodia {{schluessel_ort}}. Una clave de emergencia se guarda por separado.
- La aplicación no almacena direcciones IP. El registro del servidor web debe configurarse de modo que no registre direcciones IP [confirmar la configuración].
- Acceso anónimo: el informante recibe un número de caso y un código. Con ellos utiliza el buzón sin cuenta.
- Roles: tramitador (acceso a los casos asignados), suplente, administrador (técnica, sin acceso a los contenidos).
- Supresión automática al vencer el plazo.
- Los accesos a los casos quedan registrados.

## 3. Necesidad y proporcionalidad
- Base jurídica: art. 6, apdo. 1, letra c) RGPD en relación con las disposiciones nacionales de transposición [indicar la ley].
- Minimización de datos: campos obligatorios limitados a lo necesario, identificación voluntaria.
- Limitación del plazo de conservación: véase la regla de supresión.
- Derechos de los interesados: información conforme a los arts. 13 y 14 RGPD, limitaciones documentadas.

## 4. Riesgos
| Riesgo | Posible consecuencia | Probabilidad / gravedad | Medida | Riesgo residual |
|---|---|---|---|---|
| Acceso no autorizado | Identidad del informante revelada | [ ] | Cifrado, concepto de roles | [ ] |
| Reidentificación mediante registros | Pérdida del anonimato | [ ] | Registro del servidor web sin IP | [ ] |
| Pérdida de la clave | Pérdida de datos | [ ] | Clave de emergencia, copia de seguridad | [ ] |
| Acusación falsa | Daño reputacional | [ ] | Valoración, confidencialidad | [ ] |
| Conservación demasiado larga | Infracción de la limitación del plazo | [ ] | Supresión automática | [ ] |

## 5. Resultado
[Valoración global, riesgo residual, en su caso consulta a la autoridad de control (art. 36 RGPD)]

Revisión de la evaluación: [indicar fecha / periodicidad]. Participantes: [delegado de protección de datos, representación de los trabajadores, TI].
