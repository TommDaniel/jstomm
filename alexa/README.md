# Skill da Alexa — "Sistema"

Skill privada que deixa a Vó consultar e lançar locações por voz. Ela fica em
modo **desenvolvimento** na conta Amazon da Vó, sem passar pela loja e sem
certificação.

## Como a Vó fala

A Alexa precisa do nome da skill ("sistema") na frase. Os começos "pergunta pro sistema", "pede pro sistema" e "fala pro sistema" funcionam igual:

| Quer… | Fala |
|---|---|
| Ver vagos | "Alexa, pergunta pro sistema quais kits estão vagos" |
| Ver ocupados | "Alexa, pergunta pro sistema quais estão ocupados" |
| Resumo | "Alexa, pergunta pro sistema como estão os kits" |
| Um kit | "Alexa, pergunta pro sistema como está o kit 202" |
| Lançar aluguel | "Alexa, fala pro sistema: aluguei o kit 202 até 20 de janeiro por 900 reais" |
| Kit vagou | "Alexa, fala pro sistema: o kit 202 vagou" |
| Pagamento | "Alexa, fala pro sistema: recebi 900 reais do kit 202" |
| Hóspede em outro kit | "Alexa, fala pro sistema: troca o kit 101 para o 106" |
| Conversar | "Alexa, abre o sistema" (e depois fala normalmente) |

"Troca o kit 101 para o 106" move a reserva de hoje do 101 (ou, se não houver,
a próxima em até 60 dias). Serve principalmente para o Airbnb: o anúncio é do
101, mas o hóspede ficou no 106. As próximas sincronizações do Airbnb mantêm a
reserva no kit escolhido.

Se a Amazon recusar "sistema" no *Build* (nomes de uma palavra só às vezes são
barrados) ou se a Alexa confundir com outra coisa no teste, a alternativa mais
próxima é **"meu sistema"** ("Alexa, pergunta pro meu sistema…").

Toda ação que grava algo é repetida pela Alexa ("Vou lançar o kit 202 alugado
de hoje até 20 de janeiro, por 900 reais por mês. Confirma?") e só é salva com
"sim". Se faltar algo (o valor, por exemplo), a Alexa pergunta.

Atalhos sem o nome da skill: no app Alexa → Mais → Rotinas → nova rotina com
"Quando você disser: **kits vagos**" → ação "Personalizado: pergunta pro sistema
quais kits estão vagos". Rotinas servem para frases fixas (consultas),
não para lançar aluguel com data e valor.

## Instalar (uma vez)

1. Entre em https://developer.amazon.com/alexa/console/ask com a **mesma conta
   Amazon do Echo da Vó**. Skills em desenvolvimento só aparecem nos aparelhos
   dessa conta. (Alternativa: criar em outra conta e convidar a conta da Vó como
   beta tester em *Distribution → Availability*.)
2. *Create Skill* → nome "Sistema", idioma **Portuguese (BR)**, modelo
   *Custom*, hospedagem *Provision your own*.
3. *Interaction Model → JSON Editor*: cole `skill-package/interactionModels/custom/pt-BR.json`
   → *Save* → *Build*.
4. *Endpoint* → HTTPS → `https://jstomm.com/api/alexa` → certificado
   "My development endpoint has a certificate from a trusted certificate authority".
5. Copie o **Skill ID** (`amzn1.ask.skill....`) e coloque no `.env.prod` do servidor:

   ```
   ALEXA_SKILL_ID=amzn1.ask.skill.xxxxxxxx
   ALEXA_OWNER_EMAIL=<email de login da Vó no site>
   # Opcional, recomendado depois do primeiro teste (o userId aparece no log):
   ALEXA_ALLOWED_USER_IDS=amzn1.ask.account.xxxxxxxx
   ```

   e reinicie o app (`docker compose -f docker-compose.prod.yml up -d app`).
6. *Test* → mude para **Development** → teste no simulador ("abre o
   sistema"). Depois teste no Echo.

Com ASK CLI dá para fazer os passos 2–4 com `ask deploy` a partir de
`skill-package/`.

## Segurança

O endpoint `/api/alexa` não usa login do site. Ele aceita só requisições:
- assinadas pela Amazon (certificado `echo-api.amazon.com`, assinatura SHA-256,
  no máximo 150 s de atraso) — `AlexaRequestVerifier`;
- da skill configurada em `ALEXA_SKILL_ID`;
- das contas Alexa em `ALEXA_ALLOWED_USER_IDS`, quando preenchido.

Se o Cloudflare estiver com *Bot Fight Mode* ligado, libere `/api/alexa`.
