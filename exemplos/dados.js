// Dados de exemplo (produtos reais da loja teste; estados simulados)
window.PRODUTOS = [
  {cod:654, nome:'Cola Bastão UHU Stic 21g', ean:'40267203', st:'enviada', img:'../saida/40267203-p654-20261130-175821-ilustrativa.png', modo:'ilustrativa'},
  {cod:644, nome:'Marca-Texto Staedtler Textsurfer Classic', ean:'4007817304679', st:'gerada', img:'../saida/4007817304679-p644-20261130-175315-ilustrativa.png', modo:'ilustrativa'},
  {cod:692, nome:'Refrigerante Coca-Cola 2L', ean:'7894900011517', st:'gerada', img:'../saida/7894900011517-20261130-173713.png', modo:'referencia'},
  {cod:757, nome:'Creme Dental Colgate Total 12', ean:'7891024132005', st:'gerada', img:'../saida/7891024132005-20261130-174734-ilustrativa.png', modo:'ilustrativa'},
  {cod:721, nome:'Salgadinho de Batata Pringles Original 104g', ean:'7896004006277', st:'gerando'},
  {cod:739, nome:'Shampoo Vult Cabelos Ondulados 300ml', ean:'7899852025551', st:'fila'},
  {cod:703, nome:'Crystal sem Gás Coca-Cola 1,5L', ean:'7894900530032', st:'fila'},
  {cod:775, nome:'Mectal Pasta Gatos', ean:'7897085902335', st:'erro', erro:'OpenAI: tempo esgotado'},
  {cod:595, nome:'Lapiseira Pentel Sharp Kerry 0.5mm Azul', ean:'0072512004777', st:'sem'},
  {cod:613, nome:'Lápis Grafite Faber-Castell Grip 2001', ean:'4005401176978', st:'sem'},
  {cod:631, nome:'Caneta Gel Pilot G2 1.0mm Azul', ean:'4902505234613', st:'sem'},
  {cod:649, nome:'Corretivo em Fita Tipp-Ex Rolltape', ean:'3086123340077', st:'sem'},
  {cod:667, nome:'Tesoura Escolar Maped', ean:'3154146965109', st:'sem'},
  {cod:685, nome:'Fita Adesiva Scotch Crystal 3M', ean:'0051131592063', st:'sem'},
];
window.ROTULO = {enviada:'Enviada', gerada:'Para revisar', gerando:'Gerando…', fila:'Na fila', erro:'Erro', sem:'Sem foto'};
